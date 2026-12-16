<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SymSvel\Module\Settings\Service\CommittedWriteIncomplete;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;

/**
 * @internal Trusted editorial orchestration. NOT activated in DI/HTTP.
 * Every visibility-affecting mutation (including Languages/Settings and
 * subtree trash) must cooperate with the volume lock before activation.
 */
final readonly class EditorialImagePublication
{
    /** @param \Closure():ImageGenerationService $encoder */
    public function __construct(
        private Connection $connection,
        private EditorialPublicationLock $lock,
        private EditorialImageProjectionJournal $journal,
        private ImageGenerationRepository $generations,
        private ImagePublicProjectionService $publisher,
        private \Closure $encoder,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Caller supplies only a synchronous metadata mutation of this article.
     * All its locales are reconciled, including those sharing a generation.
     * Mutation and desired destinations commit together; physical I/O follows
     * outside SQL transactions but inside the same exclusive lock.
     * An I/O exception AFTER commit does not undo the editorial mutation.
     */
    public function mutateAndSynchronize(string $contentId,string $locale,callable $mutation): mixed
    {
        return $this->mutateAndSynchronizeBatch(
            function () use ($contentId,$locale,$mutation): mixed {
                $result = $mutation();
                if ($this->connection->fetchOne(
                    'SELECT locale FROM symsvel_content_locales WHERE content_id = ? AND locale = ?',[$contentId,$locale],
                ) === false) throw new \DomainException('contents.locale.not_found');
                return $result;
            },
            static fn () => [$contentId],
        );
    }

    /**
     * Both callbacks execute under the volume lock in the same SQL transaction.
     * The affected identity resolver runs AFTER the mutation (e.g. trash batch).
     * It must return every affected content ID, including trashed identities.
     * No storage I/O or independently committed metadata in either callback.
     * Global settings/language writers must share this connection and lock.
     *
     * @param callable(mixed):list<string> $affectedContents
     */
    public function mutateAndSynchronizeBatch(callable $mutation,callable $affectedContents): mixed
    {
        $this->assertIndependent();
        return $this->lock->run(function () use ($mutation,$affectedContents): mixed {
            $this->assertIndependent();
            [$result,$ids] = $this->connection->transactional(function () use ($mutation,$affectedContents): array {
                $result = $mutation();
                $ids = $affectedContents($result);
                if (!is_array($ids) || !array_is_list($ids)) throw new \InvalidArgumentException('contents.documents.invalid');
                foreach ($ids as $id) {
                    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D',$id)
                        || $this->connection->fetchOne('SELECT id FROM symsvel_contents WHERE id = ?',[$id]) === false) {
                        throw new \InvalidArgumentException('contents.documents.invalid');
                    }
                }
                $ids = array_values(array_unique($ids));
                sort($ids,SORT_STRING);
                foreach ($ids as $id) {
                    foreach ($this->connection->fetchFirstColumn(
                        'SELECT locale FROM symsvel_content_locales WHERE content_id = ? ORDER BY locale',[$id],
                    ) as $locale) {
                        foreach (['app','front'] as $scope) {
                            $this->journal->reconcileInTransaction($scope,$locale,$id);
                        }
                    }
                }
                return [$result,$ids];
            });
            // The metadata transaction has returned successfully. Never
            // report a subsequent failure as a CAS conflict or rollback.
            try {
                $this->assertIndependent();
                // Prioritize withdrawals over new publications across the batch.
                // A physical failure preserves all committed obligations.
                foreach ($ids as $id) $this->withdraw($id);
                foreach ($ids as $id) $this->assertCompletable($id);
                foreach ($ids as $id) $this->create($id);
            } catch (\Throwable $error) {
                $this->logger->error('contents.documents.committed_write_incomplete',[
                    'exception_class'=>$error::class,'content_ids'=>$ids,
                ]);
                throw new CommittedWriteIncomplete($error);
            }
            return $result;
        });
    }

    public function synchronize(string $contentId,string $locale): void
    {
        $this->mutateAndSynchronize($contentId,$locale,static fn () => null);
    }

    /** Exposure is shared across locales, including identities without translations. */
    public function mutateContent(string $contentId,callable $mutation): mixed
    {
        return $this->mutateAndSynchronizeBatch($mutation,static fn () => [$contentId]);
    }

    /**
     * Resolve the exact batch from the existing trash inventory, under the
     * same lock and transaction as delete/restore. On restore the evidence
     * must be captured before the repository removes the trash rows.
     */
    public function mutateTrashBatch(string $contentId,callable $mutation,bool $restoring=false): mixed
    {
        $affected=[];
        $batch=fn (): array => $this->connection->fetchFirstColumn(
            'SELECT content_id FROM symsvel_content_trash WHERE batch_id = ? ORDER BY content_id',[$contentId],
        );
        return $this->mutateAndSynchronizeBatch(
            function () use ($mutation,$restoring,$batch,&$affected): mixed {
                if ($restoring) $affected=$batch();
                $result=$mutation();
                if (!$restoring) $affected=$batch();
                return $result;
            },
            static function () use (&$affected): array {return $affected;},
        );
    }

    /** Explicit full reconciliation for a global eligibility change. */
    public function mutateAndSynchronizeAll(callable $mutation): mixed
    {
        return $this->mutateAndSynchronizeBatch($mutation,fn () => $this->connection->fetchFirstColumn(
            'SELECT id FROM symsvel_contents ORDER BY id',
        ));
    }

    private function withdraw(string $contentId): void
    {
        $attempts = $this->journal->attemptsForContent($contentId);
        // Withdraw obsolete ready files before creating new public files.
        // Never replay an interrupted native operation in the normal path.
        foreach ($attempts as $attempt) {
            $id = $attempt['id'];
            if ($this->journal->destinations($id) !== []) continue;
            if ($attempt['state'] === 'reserved') {
                $this->connection->transactional(fn () => $this->journal->cancelUnusedReservationInTransaction($id));
            } elseif ($attempt['state'] === 'ready') {
                $intent = $this->connection->transactional(fn () => $this->journal->stageWithdrawalInTransaction($id));
                $this->publisher->deleteWithdrawnBytes($intent);
                $this->connection->transactional(fn () => $this->journal->acknowledgeVerifiedWithdrawalInTransaction($intent));
            }
        }

    }

    private function assertCompletable(string $contentId): void
    {
        foreach ($this->journal->attemptsForContent($contentId) as $attempt) {
            if (!in_array($attempt['state'],['reserved','ready'],true)
                || $this->journal->destinations($attempt['id']) === []) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
        }
    }

    private function create(string $contentId): void
    {
        foreach ($this->journal->attemptsForContent($contentId) as $attempt) {
            if ($attempt['state'] === 'ready') continue;
            $id = $attempt['id'];
            $generation = $this->generations->find($attempt['generation_id'])
                ?? throw new \DomainException('contents.documents.recovery_conflict');
            $mode = $generation->plan->variants[$attempt['slot']]['mode'] ?? null;
            // Resolve worker configuration before claiming an original-size
            // representation. Derivative copy needs no raster worker.
            $encoder = match ($mode) {
                'original'=>($this->encoder)(),
                'generate'=>null,
                default=>throw new \DomainException('contents.documents.recovery_conflict'),
            };
            $this->connection->transactional(fn () => $this->journal->claimInTransaction($id));
            if ($encoder !== null) {
                $this->publisher->publishOriginalAuthorized($generation->id,$id,$encoder,EditorialDocuments::MAX_UPLOAD_BYTES);
            } else {
                $this->publisher->prepare($generation->id,$attempt['slot'],$id);
                $this->publisher->publishAuthorized($id);
            }
            $this->connection->transactional(fn () => $this->journal->markReadyInTransaction($id));
        }
    }

    private function assertIndependent(): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
    }
}
