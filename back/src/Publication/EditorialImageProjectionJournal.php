<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use SymSvel\Module\Documents\Recovery\DeletionIntent;

/**
 * @internal Metadata only; not wired to HTTP or DI.
 * All mutations require caller-owned transactions and exclusive editorial
 * ownership across state changes and subsequent physical operations.
 * Propagate failures to roll back the entire enclosing transaction.
 * A committed claim is mandatory BEFORE invoking native publication.
 */
final readonly class EditorialImageProjectionJournal
{
    private const PROJECTIONS = 'symsvel_content_public_projections';
    private const DESTINATIONS = 'symsvel_content_public_destinations';

    public function __construct(
        private Connection $connection,
        private EditorialImageDestinations $planner,
        private ImageGenerationRepository $generations,
        private ImagePublicProjectionRepository $native,
        private DocumentRepository $documents,
    ) {}

    /** Synchronize one exact destination under the caller's exclusive ownership. */
    public function reconcileInTransaction(string $scope,string $locale,string $contentId): void
    {
        $this->assertTransaction();
        if (!in_array($scope,['app','front'],true) || !preg_match('/\A[a-f0-9]{32}\z/D',$contentId)
            || !preg_match('/\A[a-z]{2,4}(?:-[a-z0-9]{2,8})*\z/D',$locale) || strlen($locale)>20) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $desired = $this->planner->desired($scope,$locale,$contentId);
        $owner = ['scope'=>$scope,'content_id'=>$contentId,'locale'=>$locale];
        $this->connection->delete(self::DESTINATIONS,$owner);
        foreach ($desired as $destination) {
            $generation = $this->generations->find($destination['generationId']) ?? throw self::conflict();
            foreach ($destination['slots'] as $slot=>$canonical) {
                $id = $this->retain($generation,$canonical);
                $this->connection->insert(self::DESTINATIONS,$owner+[
                    'projection_id'=>$id,'revision'=>$destination['revision'],
                    'upload_id'=>$destination['uploadId'],'image_usage'=>$destination['usage'],'slot'=>$slot,
                ]);
            }
        }
        // Never discard an attempt just because its last destination vanished.
    }

    private function retain(ImageGeneration $generation,string $slot): string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::PROJECTIONS.' WHERE generation_id = ? AND slot = ?',[$generation->id,$slot],
        );
        $nativeId = $this->native->projectionIdForSlot($generation,$slot);
        if ($row !== false) {
            if (!in_array($row['state'],['reserved','publishing','ready'],true)
                || ($nativeId !== null && $nativeId !== $row['id'])
                || ($row['state'] === 'reserved' && $nativeId !== null)
                || ($row['state'] === 'ready' && ($row['ready_id'] !== $row['id'] || $this->native->find($row['id']) === null))) {
                throw self::conflict();
            }
            return $row['id'];
        }
        // Never adopt an uncorrelated native attempt.
        if ($nativeId !== null) throw self::conflict();
        $id = bin2hex(random_bytes(16));
        $this->connection->insert(self::PROJECTIONS,[
            'id'=>$id,'generation_id'=>$generation->id,'slot'=>$slot,'state'=>'reserved',
        ]);
        return $id;
    }

    public function find(string $id): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) throw new \InvalidArgumentException('contents.documents.invalid');
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::PROJECTIONS.' WHERE id = ?',[$id]);
        return $row === false ? null : $row;
    }

    /** @return list<array> Internal evidence, never a public access grant. */
    public function destinations(string $id): array
    {
        $this->find($id);
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM '.self::DESTINATIONS.' WHERE projection_id = ? ORDER BY scope,content_id,locale,upload_id,image_usage,slot',[$id],
        );
    }

    /** All retained attempts owned by this article, even without destinations. */
    public function attemptsForContent(string $contentId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT p.* FROM '.self::PROJECTIONS.' p
             JOIN symsvel_image_generations g ON g.id = p.generation_id
             JOIN symsvel_content_uploads u ON u.document_id = g.original_id
             WHERE u.content_id = ? ORDER BY p.id',
            [$contentId],
        );
    }

    /** Bounded maintenance inventory; no storage or public access grant. */
    public function attemptIds(int $limit=100,?string $after=null): array
    {
        if ($limit<1 || $limit>100 || ($after!==null && !preg_match('/\A[a-f0-9]{32}\z/D',$after))) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $query=$this->connection->createQueryBuilder()->select('id')->from(self::PROJECTIONS)
            ->orderBy('id','ASC')->setMaxResults($limit);
        if ($after!==null) $query->where('id > :after')->setParameter('after',$after);
        return $query->executeQuery()->fetchFirstColumn();
    }

    /**
     * Maintenance only, under exclusive ownership. Recompute ALL exact
     * destinations without mutating journal evidence. A stale record is
     * never authority to adopt bytes or delete a still-published image.
     */
    public function assertCurrentDestinations(string $id): int
    {
        $row=$this->find($id) ?? throw self::conflict();
        $owners=$this->connection->fetchFirstColumn(
            'SELECT u.content_id FROM symsvel_content_uploads u
             JOIN symsvel_image_generations g ON g.original_id = u.document_id
             WHERE g.id = ?',[$row['generation_id']],
        );
        if (count($owners)!==1) throw self::conflict();
        $contentId=$owners[0];
        $expected=[];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT locale FROM symsvel_content_locales WHERE content_id = ? ORDER BY locale',[$contentId],
        ) as $locale) {
            foreach (['app','front'] as $scope) {
                foreach ($this->planner->desired($scope,$locale,$contentId) as $destination) {
                    if ($destination['generationId']!==$row['generation_id']) continue;
                    foreach ($destination['slots'] as $slot=>$canonical) {
                        if ($canonical!==$row['slot']) continue;
                        $expected[]=implode('|',[$scope,$contentId,$locale,$destination['revision'],
                            $destination['uploadId'],$destination['usage'],$slot]);
                    }
                }
            }
        }
        $recorded=array_map(static fn (array $destination): string => implode('|',[
            $destination['scope'],$destination['content_id'],$destination['locale'],$destination['revision'],
            $destination['upload_id'],$destination['image_usage'],$destination['slot'],
        ]),$this->destinations($id));
        sort($expected,SORT_STRING);
        sort($recorded,SORT_STRING);
        if ($expected!==$recorded) throw self::conflict();
        return count($expected);
    }

    /**
     * Read-only maintenance gate. The caller must quiesce all writers
     * for the whole deployment/Composer transaction, not just this query.
     * Never reconcile, reserve, publish, unlink or acknowledge here:
     * restoring a SQL checkpoint cannot restore physical files.
     *
     * Checks both directions (missing as well as obsolete destinations),
     * exact native identity, and unfinished attempts. This is metadata
     * consistency, not a proof of physical integrity or volume identity.
     */
    public function assertMaintenanceConsistent(): void
    {
        $expected=[];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT content_id,locale FROM symsvel_content_locales WHERE published_revision IS NOT NULL ORDER BY content_id,locale',
        ) as $locale) {
            foreach (['app','front'] as $scope) {
                foreach ($this->planner->desired($scope,$locale['locale'],$locale['content_id']) as $destination) {
                    foreach ($destination['slots'] as $slot=>$canonical) {
                        $key=$destination['generationId'].'|'.$canonical;
                        $expected[$key][]=implode('|',[$scope,$locale['content_id'],$locale['locale'],
                            $destination['revision'],$destination['uploadId'],$destination['usage'],$slot]);
                    }
                }
            }
        }
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.self::PROJECTIONS.' ORDER BY id') as $attempt) {
            $id=$attempt['id'];
            $key=$attempt['generation_id'].'|'.$attempt['slot'];
            if ($attempt['state']!=='ready' || $attempt['ready_id']!==$id
                || $attempt['deletion_id']!==null || !isset($expected[$key])) {
                throw self::conflict();
            }
            $native=$this->native->find($id);
            if ($native===null || $native->generation->id!==$attempt['generation_id'] || $native->slot!==$attempt['slot']) {
                throw self::conflict();
            }
            $recorded=array_map(static fn (array $destination): string => implode('|',[
                $destination['scope'],$destination['content_id'],$destination['locale'],$destination['revision'],
                $destination['upload_id'],$destination['image_usage'],$destination['slot'],
            ]),$this->destinations($id));
            sort($expected[$key],SORT_STRING);
            sort($recorded,SORT_STRING);
            if ($recorded!==$expected[$key]) throw self::conflict();
            unset($expected[$key]);
        }
        if ($expected!==[]) throw self::conflict();
        // Do not assume that every native projection is owned by Contents.
        // But an original belonging to this module must have owner evidence.
        if ($this->connection->fetchOne(
            'SELECT n.document_id FROM symsvel_image_public_projections n
             JOIN symsvel_image_generations g ON g.id = n.generation_id
             JOIN symsvel_content_uploads u ON u.document_id = g.original_id
             LEFT JOIN '.self::PROJECTIONS.' p ON p.id = n.document_id
             WHERE p.id IS NULL',
        )!==false) throw self::conflict();
    }

    /** Maintenance-only correlation; native repository rechecks exact state. */
    public function stageInterruptedWithdrawalInTransaction(ImagePublicProjection $projection,string $nativeState): DeletionIntent
    {
        $this->assertTransaction();
        $id=$projection->document->id;
        $row=$this->find($id) ?? throw self::conflict();
        if ($row['state']!=='publishing' || $row['ready_id']!==null || $row['deletion_id']!==null
            || $row['generation_id']!==$projection->generation->id || $row['slot']!==$projection->slot
            || $this->assertCurrentDestinations($id)!==0
            || !in_array($nativeState,['prepared','publishing','ready'],true)
            || $this->connection->update(self::PROJECTIONS,['state'=>'withdrawing'],['id'=>$id,'state'=>'publishing'])!==1) {
            throw self::conflict();
        }
        $intent=$nativeState==='ready'
            ? $this->native->requestWithdrawalInTransaction($projection)
            : $this->native->requestIncompleteWithdrawalInTransaction($projection,$nativeState);
        if ($intent->id!==$id || $this->connection->update(self::PROJECTIONS,
            ['deletion_id'=>$id],['id'=>$id,'state'=>'withdrawing'])!==1) throw self::conflict();
        return $intent;
    }

    /** Only an unclaimed, never-native reservation can be cancelled online. */
    public function cancelUnusedReservationInTransaction(string $id): void
    {
        $this->assertTransaction();
        $row = $this->find($id) ?? throw self::conflict();
        $generation = $this->generations->find($row['generation_id']) ?? throw self::conflict();
        if ($row['state'] !== 'reserved' || $row['ready_id'] !== null || $row['deletion_id'] !== null
            || $this->destinations($id) !== []
            || $this->native->projectionIdForSlot($generation,$row['slot']) !== null
            || $this->documents->find($id) !== null || $this->documents->findPending($id) !== null
            || $this->documents->findDeletion($id) !== null
            || $this->connection->delete(self::PROJECTIONS,['id'=>$id,'state'=>'reserved']) !== 1) {
            throw self::conflict();
        }
    }

    /** Single irreversible claim; commit before any native I/O. */
    public function claimInTransaction(string $id): void
    {
        $this->assertTransaction();
        $row = $this->find($id) ?? throw self::conflict();
        $generation = $this->generations->find($row['generation_id']) ?? throw self::conflict();
        if ($row['state'] !== 'reserved' || $this->destinations($id) === []
            || $this->native->projectionIdForSlot($generation,$row['slot']) !== null
            || $this->connection->update(self::PROJECTIONS,['state'=>'publishing'],['id'=>$id,'state'=>'reserved']) !== 1) {
            throw self::conflict();
        }
    }

    /** Called after native promotion (or independently verified recovery). */
    public function markReadyInTransaction(string $id): void
    {
        $this->assertTransaction();
        $row = $this->find($id) ?? throw self::conflict();
        $native = $this->native->find($id) ?? throw self::conflict();
        if ($row['state'] !== 'publishing' || $row['generation_id'] !== $native->generation->id
            || $row['slot'] !== $native->slot || $this->destinations($id) === []
            || $this->connection->update(self::PROJECTIONS,['state'=>'ready','ready_id'=>$id],['id'=>$id,'state'=>'publishing']) !== 1) {
            throw self::conflict();
        }
    }

    /** Stage last-destination withdrawal atomically with the native journal. */
    public function stageWithdrawalInTransaction(string $id): DeletionIntent
    {
        $this->assertTransaction();
        $row = $this->find($id) ?? throw self::conflict();
        $native = $this->native->find($id) ?? throw self::conflict();
        if ($row['state'] !== 'ready' || $row['ready_id'] !== $id || $row['generation_id'] !== $native->generation->id
            || $row['slot'] !== $native->slot || $this->destinations($id) !== []
            || $this->connection->update(self::PROJECTIONS,['state'=>'withdrawing','ready_id'=>null],['id'=>$id,'state'=>'ready']) !== 1) {
            throw self::conflict();
        }
        $intent = $this->native->requestWithdrawalInTransaction($native);
        if ($this->connection->update(self::PROJECTIONS,['deletion_id'=>$intent->id],['id'=>$id,'state'=>'withdrawing']) !== 1) {
            throw self::conflict();
        }
        return $intent;
    }

    /**
     * Caller MUST have observed successful native unlink or independently
     * verified absence under the maintenance contract. No online inference.
     */
    public function acknowledgeVerifiedWithdrawalInTransaction(DeletionIntent $intent): void
    {
        $this->assertTransaction();
        $id = $intent->id;
        $row = $this->find($id) ?? throw self::conflict();
        if ($row['state'] !== 'withdrawing' || $row['deletion_id'] !== $id || $this->destinations($id) !== []
            || $this->documents->findDeletion($id) != $intent
            || $this->connection->delete(self::PROJECTIONS,['id'=>$id,'state'=>'withdrawing','deletion_id'=>$id]) !== 1) {
            throw self::conflict();
        }
        $this->documents->completePublicProjectionDeletionInTransaction($intent);
    }

    private function assertTransaction(): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
    }

    private static function conflict(): \DomainException
    {
        return new \DomainException('contents.documents.recovery_conflict');
    }
}
