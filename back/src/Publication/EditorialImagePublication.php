<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;

/**
 * @internal Trusted single-article orchestration. NOT activated in DI/HTTP.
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
        $this->assertIndependent();
        return $this->lock->run(function () use ($contentId,$locale,$mutation): mixed {
            $this->assertIndependent();
            $result = $this->connection->transactional(function () use ($contentId,$locale,$mutation): mixed {
                $result = $mutation();
                $locales = $this->connection->fetchFirstColumn(
                    'SELECT locale FROM symsvel_content_locales WHERE content_id = ? ORDER BY locale',[$contentId],
                );
                if (!in_array($locale,$locales,true)) throw new \DomainException('contents.locale.not_found');
                foreach ($locales as $destinationLocale) {
                    foreach (['app','front'] as $scope) {
                        $this->journal->reconcileInTransaction($scope,$destinationLocale,$contentId);
                    }
                }
                return $result;
            });
            $this->assertIndependent();
            $this->complete($contentId);
            return $result;
        });
    }

    public function synchronize(string $contentId,string $locale): void
    {
        $this->mutateAndSynchronize($contentId,$locale,static fn () => null);
    }

    private function complete(string $contentId): void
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

        $attempts = $this->journal->attemptsForContent($contentId);
        foreach ($attempts as $attempt) {
            if (!in_array($attempt['state'],['reserved','ready'],true)
                || $this->journal->destinations($attempt['id']) === []) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
        }
        foreach ($attempts as $attempt) {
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
