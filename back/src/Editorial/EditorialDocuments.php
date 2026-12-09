<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\UploadPolicy;

/** Trusted business service only. The caller must enforce BO authorization. */
final readonly class EditorialDocuments
{
    public function __construct(
        private Connection $connection,
        private ContentRepository $contents,
        private DocumentService $documents,
        private DocumentRecovery $recovery,
    ) {}

    /** A durable business reservation always precedes filesystem mutation. */
    public function upload(string $contentId, string $locale, UploadedFile $file): string
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $this->contents->state($contentId, $locale);
        $id = bin2hex(random_bytes(16));
        $this->connection->insert('symsvel_content_uploads', [
            'id' => $id, 'content_id' => $contentId, 'locale' => $locale,
            'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);

        // No blind deletion on failure. The exclusive folder identifies the
        // attempt even if the worker dies before recording the document ID.
        $document = $this->documents->upload($file, DocumentVisibility::PRIVATE, self::policy(), self::folder($id));
        $this->bind($id, $document);
        return $id;
    }

    /** Scoped ready upload inventory; no storage key or underlying document identity. */
    public function available(string $contentId, string $locale, ?string $after = null): array
    {
        $this->contents->state($contentId, $locale);
        if ($after !== null) {
            self::folder($after);
        }
        $query = $this->connection->createQueryBuilder()
            ->select('u.id', 'd.original_name', 'd.mime_type', 'd.size')
            ->from('symsvel_content_uploads', 'u')
            ->innerJoin('u', 'symsvel_documents', 'd', 'd.id = u.document_id')
            ->where('u.content_id = :content AND u.locale = :locale AND d.visibility = :visibility AND d.state = :state')
            ->setParameters(['content'=>$contentId,'locale'=>$locale,'visibility'=>'private','state'=>'ready'])
            ->orderBy('u.id', 'ASC')->setMaxResults(100);
        if ($after !== null) {
            $query->andWhere('u.id > :after')->setParameter('after', $after);
        }
        return array_map(self::presentation(...), $query->executeQuery()->fetchAllAssociative());
    }

    /** Access must be authorized by the caller, including revision membership for public reads. */
    public function ownedDocument(string $contentId, string $locale, string $upload): ?Document
    {
        self::folder($upload);
        if ($this->contents->isTrashed($contentId)) return null;
        $row = $this->connection->fetchAssociative(
            'SELECT document_id FROM symsvel_content_uploads WHERE id = ? AND content_id = ? AND locale = ?',
            [$upload, $contentId, $locale],
        );
        if ($row === false || $row['document_id'] === null) {
            return null;
        }
        $document = $this->documents->find($row['document_id']);
        if ($document === null || $document->visibility !== DocumentVisibility::PRIVATE
            || $document->size > self::policy()->maxBytes
            || !isset(self::policy()->allowedTypes[$document->mimeType])
            || $document->storageKey !== self::folder($upload).'/'.$document->id.'.'.self::policy()->extensionFor($document->mimeType)) {
            return null;
        }
        return $document;
    }

    private static function presentation(array $row): array
    {
        return ['id'=>$row['id'], 'originalName'=>$row['original_name'], 'mimeType'=>$row['mime_type'],
            'size'=>(int) $row['size'], 'visibility'=>'private'];
    }

    /** Maintenance only, with writers quiesced and the correct volume mounted. */
    public function inspect(string $id): ?array
    {
        $row = $this->reservation($id);
        if ($row === null) {
            return null;
        }
        return ['reservation' => $row, 'evidence' => $this->recovery->inspectExclusiveFolder(self::folder($id))];
    }

    /** Maintenance only; explicit adoption of verified ready bytes. Never promotes pending files or deletes. */
    public function recoverReady(string $id): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $result = $this->inspect($id);
        $entry = $result['evidence'] ?? null;
        if ($entry === null || $entry['phase'] !== 'ready' || $entry['status'] !== RecoveryStatus::VERIFIED
            || $entry['visibility'] !== DocumentVisibility::PRIVATE) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $document = $this->documents->find($entry['id']);
        if ($document === null) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $this->bind($id, $document);
    }

    /** Keyset maintenance inventory, including incomplete reservations. */
    public function reservations(?string $after = null): array
    {
        if ($after !== null) {
            self::folder($after);
        }
        $query = $this->connection->createQueryBuilder()
            ->select('id', 'content_id', 'locale', 'document_id', 'created_at')
            ->from('symsvel_content_uploads')->orderBy('id', 'ASC')->setMaxResults(100);
        if ($after !== null) {
            $query->where('id > :after')->setParameter('after', $after);
        }
        return $query->executeQuery()->fetchAllAssociative();
    }

    private function reservation(string $id): ?array
    {
        self::folder($id);
        $row = $this->connection->fetchAssociative('SELECT * FROM symsvel_content_uploads WHERE id = ?', [$id]);
        return $row === false ? null : $row;
    }

    private function bind(string $id, Document $document): void
    {
        $policy = self::policy();
        if ($document->visibility !== DocumentVisibility::PRIVATE
            || $document->size > $policy->maxBytes
            || $document->storageKey !== self::folder($id).'/'.$document->id.'.'.$policy->extensionFor($document->mimeType)) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $row = $this->reservation($id);
        if ($row === null) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        if ($row['document_id'] === $document->id) {
            return;
        }
        if ($row['document_id'] !== null || $this->connection->executeStatement(
            'UPDATE symsvel_content_uploads SET document_id = ? WHERE id = ? AND document_id IS NULL', [$document->id, $id],
        ) !== 1) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
    }

    private static function folder(string $id): string
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        return 'contents/uploads/'.$id;
    }

    private static function policy(): UploadPolicy
    {
        return new UploadPolicy(10 * 1024 * 1024, [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
            'image/webp' => 'webp', 'image/avif' => 'avif', 'application/pdf' => 'pdf', 'text/plain' => 'txt',
        ]);
    }
}
