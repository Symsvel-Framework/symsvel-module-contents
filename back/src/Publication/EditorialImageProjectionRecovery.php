<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\ImagePublicProjectionRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;

/**
 * @internal Explicit maintenance only, not DI/HTTP/automatic retry.
 * Tooling must quiesce ALL writers, verify the mounted storage and enforce
 * exclusive operator access. The volume lock is additional protection,
 * not proof of those prerequisites. No age-based deletion or inference
 * of absence from an unavailable volume.
 */
final readonly class EditorialImageProjectionRecovery
{
    public function __construct(
        private Connection $connection,
        private EditorialPublicationLock $lock,
        private EditorialImageProjectionJournal $journal,
        private ImagePublicProjectionRecovery $native,
        private DocumentRepository $documents,
        private ImagePublicProjectionService $publisher,
    ) {}

    /** Read-only evidence. A missing native record is not proof of absence. */
    public function inspect(string $id): ?array
    {
        return $this->locked(function () use ($id): ?array {
            $row=$this->journal->find($id);
            if ($row===null) return null;
            $report=$this->native->inspect($id);
            $this->assertCorrelation($row,$report);
            return [
                'attempt'=>$row,'destinations'=>$this->journal->destinations($id),
                'native'=>$report,'withdrawal'=>$row['state']==='withdrawing'?$this->native->inspectWithdrawal($id):null,
            ];
        });
    }

    /** Adopt only an exact verified native publication with live authority. */
    public function recoverAuthorizedCreation(string $id): void
    {
        $this->locked(function () use ($id): void {
            $row=$this->journal->find($id) ?? throw self::conflict();
            $report=$this->native->inspect($id);
            $this->assertCorrelation($row,$report);
            if ($row['state']!=='publishing' || $report===null
                || !in_array($report['state'],['publishing','ready'],true)
                || $report['source']!==RecoveryStatus::VERIFIED || $report['public']!==RecoveryStatus::VERIFIED
                || $this->journal->assertCurrentDestinations($id)<1) throw self::conflict();
            if ($report['state']==='publishing') $this->native->recoverAuthorizedCreation($id);
            $this->connection->transactional(fn () => $this->journal->markReadyInTransaction($id));
        });
    }

    /** Stage an explicitly abandoned native creation only after all authority is withdrawn. */
    public function stageAbandonedCreation(string $id): void
    {
        $this->locked(function () use ($id): void {
            $row=$this->journal->find($id) ?? throw self::conflict();
            $report=$this->native->inspect($id);
            $this->assertCorrelation($row,$report);
            if ($row['state']!=='publishing' || $report===null
                || $this->journal->assertCurrentDestinations($id)!==0) throw self::conflict();
            if ($report['state']==='ready') {
                if (!in_array($report['public'],[RecoveryStatus::VERIFIED,RecoveryStatus::NOT_VISIBLE],true)) {
                    throw self::conflict();
                }
            } else {
                $report=$this->native->inspectAbandonable($id);
                $this->assertCorrelation($row,$report);
            }
            $this->connection->transactional(fn () => $this->journal->stageInterruptedWithdrawalInTransaction(
                $report['projection'],$report['state'],
            ));
        });
    }

    /**
     * Confirmed missing is an explicit operator assertion AFTER independent
     * verification of the mounted volume and exact key. It is not a force flag.
     */
    public function resumeWithdrawal(string $id,bool $confirmedMissing=false): void
    {
        $this->locked(function () use ($id,$confirmedMissing): void {
            $row=$this->journal->find($id) ?? throw self::conflict();
            if ($row['state']!=='withdrawing' || $row['deletion_id']!==$id || $row['ready_id']!==null
                || $this->journal->assertCurrentDestinations($id)!==0 || $this->native->inspect($id)!==null) {
                throw self::conflict();
            }
            $intent=$this->documents->findDeletion($id) ?? throw self::conflict();
            $status=$this->native->inspectWithdrawal($id);
            if ($confirmedMissing) {
                if ($status!==RecoveryStatus::NOT_VISIBLE) throw self::conflict();
            } else {
                if ($status!==RecoveryStatus::PRESENT) throw self::conflict();
                $this->publisher->deleteWithdrawnBytes($intent);
            }
            $this->connection->transactional(fn () => $this->journal->acknowledgeVerifiedWithdrawalInTransaction($intent));
        });
    }

    private function assertCorrelation(array $row,?array $report): void
    {
        if ($report===null) return;
        $projection=$report['projection'];
        if ($projection->document->id!==$row['id'] || $projection->generation->id!==$row['generation_id']
            || $projection->slot!==$row['slot']) throw self::conflict();
    }

    private function locked(callable $work): mixed
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        return $this->lock->run($work);
    }

    private static function conflict(): \DomainException
    {
        return new \DomainException('contents.documents.recovery_conflict');
    }
}
