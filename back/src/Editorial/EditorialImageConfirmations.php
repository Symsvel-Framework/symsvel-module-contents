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

/**
 * @internal Consumer-owned confirmation evidence, not an HTTP API.
 * Caller MUST derive actor from the authorized BO gate, never request JSON.
 * Time is trusted server time in UTC epoch seconds. No raster work in a
 * transaction. Claimed intents remain durable until business reconciliation.
 */
final readonly class EditorialImageConfirmations
{
    private const TABLE = 'symsvel_content_image_confirmations';
    public const TTL_SECONDS = 600;

    public function __construct(
        private Connection $connection,
        private ContentRepository $contents,
        private EditorialDocuments $documents,
    ) {}

    /** @return array{id:string,expiresAt:int} Browser receives only opaque ID and expiry. */
    public function issue(
        int $actor, string $contentId, string $locale, string $upload,
        ImageImportConfirmation $receipt, int $now,
    ): array {
        $this->assertIndependent($actor,$now);
        $id = bin2hex(random_bytes(16));
        $expires = $now+self::TTL_SECONDS;
        try {
            $this->connection->transactional(function () use ($actor,$contentId,$locale,$upload,$receipt,$id,$expires): void {
                $document = $this->lockOwner($contentId,$locale,$upload);
                $receipt->assertTarget($document->id,$receipt->usage);
                $this->connection->insert(self::TABLE,[
                    'id'=>$id,'content_id'=>$contentId,'locale'=>$locale,'upload_id'=>$upload,
                    'original_id'=>$document->id,'actor_id'=>$actor,'image_usage'=>$receipt->usage->value,
                    'receipt'=>$receipt->encode(),'expires_at'=>$expires,'state'=>'pending',
                ],['actor_id'=>Types::BIGINT,'expires_at'=>Types::BIGINT]);
            });
        } catch (UniqueConstraintViolationException $error) {
            throw self::conflict();
        }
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

    /** Explicit cancellation of a pending intent, even expired; never deletes the original. */
    public function cancel(
        string $id, int $actor, string $contentId, string $locale, string $upload,
        ImageUsage $usage, int $now,
    ): void {
        $this->assertIndependent($actor,$now);
        self::assertId($id);
        $this->connection->transactional(function () use ($id,$actor,$contentId,$locale,$upload,$usage): void {
            $document = $this->lockOwner($contentId,$locale,$upload);
            $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ?',[$id]);
            if ($row === false || $row['content_id'] !== $contentId || $row['locale'] !== $locale
                || $row['upload_id'] !== $upload || $row['original_id'] !== $document->id
                || (string)$row['actor_id'] !== (string)$actor || $row['image_usage'] !== $usage->value
                || $row['state'] !== 'pending') {
                throw self::conflict();
            }
            if ($this->connection->delete(self::TABLE,['id'=>$id,'state'=>'pending']) !== 1) {
                throw self::conflict();
            }
        });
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
        $document = $this->documents->ownedDocument($contentId,$locale,$upload);
        if ($document === null || !in_array($document->mimeType,ContentRepository::COVER_TYPES,true)) {
            throw self::conflict();
        }
        return $document;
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
