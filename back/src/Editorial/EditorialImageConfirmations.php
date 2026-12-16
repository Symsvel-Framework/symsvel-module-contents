<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\Image\ImageImportConfirmation;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Recovery\ImageGenerationRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;

/**
 * @internal Consumer-owned confirmation evidence, not an HTTP API.
 * Caller MUST derive actor from the authorized BO gate, never request JSON.
 * Time is trusted server time in UTC epoch seconds. No raster work in a
 * transaction. Claimed intents remain durable until business reconciliation.
 */
final readonly class EditorialImageConfirmations
{
    private const TABLE = 'symsvel_content_image_confirmations';
    private const BINDINGS = 'symsvel_content_image_generations';
    private ImageGenerationRepository $generations;
    public const TTL_SECONDS = 600;

    public function __construct(
        private Connection $connection,
        private ContentRepository $contents,
        private EditorialDocuments $documents,
    ) {
        $this->generations = new ImageGenerationRepository($connection);
    }

    /**
     * Allocate the server-only attempt/generation ID before invoking begin.
     * Processing does not expire: an interrupted attempt needs reconciliation.
     */
    public function reserve(int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,int $now): string
    {
        $this->assertIndependent($actor,$now);
        $id = bin2hex(random_bytes(16));
        try {
            $this->connection->transactional(function () use ($actor,$contentId,$locale,$upload,$usage,$id): void {
                $document = $this->lockOwner($contentId,$locale,$upload);
                $this->assertPreparingUsage($upload,$usage);
                if ($this->bindingId($upload,$usage) !== null) {
                    throw self::conflict();
                }
                $this->connection->insert(self::TABLE,[
                    'id'=>$id,'content_id'=>$contentId,'locale'=>$locale,'upload_id'=>$upload,
                    'original_id'=>$document->id,'actor_id'=>$actor,'image_usage'=>$usage->value,
                    'receipt'=>null,'expires_at'=>null,'state'=>'processing',
                ],['actor_id'=>Types::BIGINT]);
            });
        } catch (UniqueConstraintViolationException $error) {
            throw self::conflict();
        }
        return $id;
    }

    /** @return array{id:string,expiresAt:int} Only opaque ID and expiry cross HTTP. */
    public function recordWarning(
        string $id,int $actor,string $contentId,string $locale,string $upload,ImageImportConfirmation $receipt,int $now,
    ): array {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        $expires = $now+self::TTL_SECONDS;
        $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$receipt,$expires): void {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $row = $this->scopedAttempt($id,$actor,$contentId,$locale,$upload,$receipt->usage,$document);
            $receipt->assertTarget($document->id,$receipt->usage);
            if ($row['state'] !== 'processing' || $row['receipt'] !== null
                || $this->generations->find($id) !== null || $this->generations->findPending($id) !== null
                || $this->connection->update(self::TABLE,[
                    'receipt'=>$receipt->encode(),'expires_at'=>$expires,'state'=>'pending',
                ],['id'=>$id,'state'=>'processing'],['expires_at'=>Types::BIGINT]) !== 1) {
                throw self::conflict();
            }
        });
        return ['id'=>$id,'expiresAt'=>$expires];
    }

    /**
     * Atomic single claim. Returns retained evidence only to the server.
     * No automatic reset on a later ambiguous worker or business failure.
     */
    public function claim(
        string $id, int $actor, string $contentId, string $locale, string $upload,
        ImageUsage $usage, bool $confirmed, int $now,
    ): ImageImportConfirmation {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        if (!$confirmed) {
            throw self::conflict();
        }
        return $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$usage,$now): ImageImportConfirmation {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ?',[$id]);
            if ($row === false || $row['content_id'] !== $contentId || $row['locale'] !== $locale
                || $row['upload_id'] !== $upload || $row['original_id'] !== $document->id
                || (string)$row['actor_id'] !== (string)$actor || $row['image_usage'] !== $usage->value
                || $row['state'] !== 'pending' || (int)$row['expires_at'] <= $now) {
                throw self::conflict();
            }
            $receipt = ImageImportConfirmation::decode((string)$row['receipt']);
            $receipt->assertTarget($document->id,$usage);
            if ($this->connection->executeStatement(
                'UPDATE '.self::TABLE.' SET state = ? WHERE id = ? AND state = ? AND expires_at > ?',
                ['claimed',$id,'pending',$now],
            ) !== 1) {
                throw self::conflict();
            }
            return $receipt;
        });
    }

    /** Explicit cancellation of a pending intent, even expired; returns whether initial upload is hidden. */
    public function cancel(
        string $id, int $actor, string $contentId, string $locale, string $upload,
        ImageUsage $usage, int $now,
    ): bool {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        return $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$usage): bool {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ?',[$id]);
            if ($row === false || $row['content_id'] !== $contentId || $row['locale'] !== $locale
                || $row['upload_id'] !== $upload || $row['original_id'] !== $document->id
                || (string)$row['actor_id'] !== (string)$actor || $row['image_usage'] !== $usage->value
                || $row['state'] !== 'pending') {
                throw self::conflict();
            }
            $preparing = $this->assertPreparingUsage($upload,$usage);
            if ($this->generations->find($id) !== null || $this->generations->findPending($id) !== null
                || $this->connection->delete(self::TABLE,['id'=>$id,'state'=>'pending']) !== 1) {
                throw self::conflict();
            }
            return $preparing;
        });
    }

    /**
     * @internal Only the synchronous owner of a definitively refused attempt
     * may release it. Never call after ambiguous worker/transport/DB failure.
     * A native generation (pending or ready) prevents release.
     */
    public function releaseRejected(
        string $id,int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,string $state,int $now,
    ): bool {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        if (!in_array($state,['processing','claimed'],true)) throw self::conflict();
        return $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$usage,$state): bool {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $preparing = $this->assertPreparingUsage($upload,$usage);
            $row = $this->scopedAttempt($id,$actor,$contentId,$locale,$upload,$usage,$document);
            if ($row['state'] !== $state || $this->generations->find($id) !== null
                || $this->generations->findPending($id) !== null
                || $this->connection->delete(self::TABLE,['id'=>$id,'state'=>$state]) !== 1) {
                throw self::conflict();
            }
            return $preparing;
        });
    }

    /**
     * Finalize the exact ready generation returned by the trusted worker.
     * No raster or filesystem I/O here. Insert restrictive binding and remove
     * the attempt in one transaction. Never replace an existing binding.
     */
    public function complete(
        string $id,int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,int $now,
    ): ImageGeneration {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        return $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$usage): ImageGeneration {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $preparing = $this->assertPreparingUsage($upload,$usage);
            $row = $this->scopedAttempt($id,$actor,$contentId,$locale,$upload,$usage,$document);
            $generation = $this->generations->find($id);
            if ($generation === null || $generation->original != $document || $generation->usage !== $usage
                || $this->bindingId($upload,$usage) !== null) {
                throw self::conflict();
            }
            if ($row['state'] === 'processing') {
                if ($row['receipt'] !== null || $generation->confirmed || $generation->plan->requiresConfirmation()) {
                    throw self::conflict();
                }
            } elseif ($row['state'] === 'claimed') {
                $receipt = ImageImportConfirmation::decode((string)$row['receipt']);
                $receipt->assertTarget($document->id,$usage);
                if (!$generation->confirmed || $generation->width !== $receipt->width
                    || $generation->height !== $receipt->height || $generation->plan->version !== $receipt->planVersion
                    || $generation->plan->insufficient !== $receipt->insufficient) {
                    throw self::conflict();
                }
            } else {
                throw self::conflict();
            }
            $this->connection->insert(self::BINDINGS,[
                'upload_id'=>$upload,'image_usage'=>$usage->value,'generation_id'=>$id,
            ]);
            if ($preparing && $this->connection->update('symsvel_content_uploads',[
                'preparing_usage'=>null,
            ],['id'=>$upload,'preparing_usage'=>$usage->value,'document_id'=>$document->id]) !== 1) {
                throw self::conflict();
            }
            if ($this->connection->delete(self::TABLE,['id'=>$id,'state'=>$row['state']]) !== 1) {
                throw self::conflict();
            }
            return $generation;
        });
    }

    /** Read-only maintenance inventory; opaque IDs, no guessing the latest generation. */
    public function attemptIds(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 1000) throw self::conflict();
        if ($after !== null) self::assertId($after);
        $query = $this->connection->createQueryBuilder()->select('id')->from(self::TABLE)
            ->orderBy('id','ASC')->setMaxResults($limit);
        if ($after !== null) $query->where('id > :after')->setParameter('after',$after);
        return $query->executeQuery()->fetchFirstColumn();
    }

    /**
     * Maintenance only, writers quiesced, correct volume, exclusive access.
     * Explicitly adopt the exact ready and physically verified generation;
     * never promote pending generations here or infer success from absence.
     */
    public function recoverReady(string $id,ImageGenerationRecovery $recovery,int $now): ImageGeneration
    {
        self::assertId($id);
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ?',[$id]);
        if ($row === false || !in_array($row['state'],['processing','claimed'],true)) throw self::conflict();
        $report = $recovery->inspectReady($id);
        if ($report === null || $report['original'] !== RecoveryStatus::VERIFIED) throw self::conflict();
        foreach ($report['outputs'] as $status) {
            if ($status !== RecoveryStatus::VERIFIED) throw self::conflict();
        }
        return $this->complete($id,(int)$row['actor_id'],$row['content_id'],$row['locale'],$row['upload_id'],
            ImageUsage::from($row['image_usage']),$now);
    }

    /** @internal Caller must already enforce ownership and authorization. */
    public function bindingId(string $upload,ImageUsage $usage): ?string
    {
        self::assertId($upload);
        $id = $this->connection->fetchOne('SELECT generation_id FROM '.self::BINDINGS.' WHERE upload_id = ? AND image_usage = ?',[$upload,$usage->value]);
        if ($id === false) return null;
        self::assertId((string)$id);
        return (string)$id;
    }

    private function scopedAttempt(
        string $id,int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,Document $document,
    ): array {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ?',[$id]);
        if ($row === false || $row['content_id'] !== $contentId || $row['locale'] !== $locale
            || $row['upload_id'] !== $upload || $row['original_id'] !== $document->id
            || (string)$row['actor_id'] !== (string)$actor || $row['image_usage'] !== $usage->value) {
            throw self::conflict();
        }
        return $row;
    }

    /** Match the existing editorial lock order used by purge and revision writes. */
    private function lockOwner(string $contentId,string $locale,string $upload): Document
    {
        $this->connection->executeStatement(
            'UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?',
            [$contentId,$locale],
        );
        $this->connection->executeStatement(
            'UPDATE symsvel_contents SET revision_generation = revision_generation WHERE id = ?',[$contentId],
        );
        $this->contents->state($contentId,$locale);
        $document = $this->documents->ownedOriginal($contentId,$locale,$upload);
        if ($document === null || !in_array($document->mimeType,ContentRepository::COVER_TYPES,true)) {
            throw self::conflict();
        }
        return $document;
    }

    /** Called under editorial locks. Null is a previously available upload. */
    private function assertPreparingUsage(string $upload,ImageUsage $usage): bool
    {
        $preparing = $this->connection->fetchOne('SELECT preparing_usage FROM symsvel_content_uploads WHERE id = ?',[$upload]);
        if ($preparing !== null && $preparing !== $usage->value) {
            throw self::conflict();
        }
        return $preparing !== null;
    }

    private function assertIndependent(int $actor,int $now): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()
            || $actor < 1 || $now < 1 || $now > PHP_INT_MAX-self::TTL_SECONDS) {
            throw self::conflict();
        }
    }

    private static function assertId(string $id): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw self::conflict();
        }
    }

    private static function conflict(): \DomainException
    {
        return new \DomainException('contents.documents.recovery_conflict');
    }
}
