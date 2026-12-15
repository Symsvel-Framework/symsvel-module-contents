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
            ->select('u.id', 'd.original_name', 'd.mime_type', 'd.size',
                'CASE WHEN EXISTS (SELECT 1 FROM symsvel_content_revision_documents rd WHERE rd.upload_id = u.id)
                    OR EXISTS (SELECT 1 FROM symsvel_content_revision_covers rc WHERE rc.upload_id = u.id)
                    THEN 0 ELSE 1 END AS can_purge')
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
        $item = ['id'=>$row['id'], 'originalName'=>$row['original_name'], 'mimeType'=>$row['mime_type'],
            'size'=>(int) $row['size'], 'visibility'=>'private'];
        if (in_array($row['mime_type'], ContentRepository::COVER_TYPES, true)) $item['canPurge'] = (int) $row['can_purge'] === 1;
        return $item;
    }

    /** Permanently delete an unused raster upload. The caller authorizes contents:edit. */
    public function purgeImage(string $contentId, string $locale, string $upload): bool
    {
        self::folder($upload);
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $document = $this->connection->transactional(function () use ($contentId, $locale, $upload): ?Document {
            $this->connection->executeStatement(
                'UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?',
                [$contentId,$locale],
            );
            $this->connection->executeStatement(
                'UPDATE symsvel_contents SET revision_generation = revision_generation WHERE id = ?', [$contentId],
            );
            $this->contents->state($contentId,$locale);
            $row = $this->reservation($upload);
            if ($row === null || $row['content_id'] !== $contentId || $row['locale'] !== $locale) return null;
            if ($row['deleting_document_id'] !== null) throw new \DomainException('contents.documents.recovery_conflict');
            $document = $this->ownedDocument($contentId,$locale,$upload);
            if ($document === null) return null;
            if (!in_array($document->mimeType, ContentRepository::COVER_TYPES, true)) {
                throw new \InvalidArgumentException('contents.documents.invalid');
            }
            if ($this->connection->fetchOne('SELECT upload_id FROM symsvel_content_revision_documents WHERE upload_id = ?',[$upload]) !== false
                || $this->connection->fetchOne('SELECT upload_id FROM symsvel_content_revision_covers WHERE upload_id = ?',[$upload]) !== false) {
                throw new \DomainException('contents.documents.referenced');
            }
            // Until coordinated generation withdrawal is available, refuse
            // before recording a deletion intent that cannot be completed.
            if ($this->connection->fetchOne('SELECT id FROM symsvel_content_image_confirmations WHERE upload_id = ?',[$upload]) !== false
                || $this->connection->fetchOne('SELECT generation_id FROM symsvel_content_image_generations WHERE upload_id = ?',[$upload]) !== false) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            if ($this->connection->executeStatement(
                'UPDATE symsvel_content_uploads SET deleting_document_id = document_id, document_id = NULL
                 WHERE id = ? AND content_id = ? AND locale = ? AND document_id = ? AND deleting_document_id IS NULL',
                [$upload,$contentId,$locale,$document->id],
            ) !== 1) throw new \DomainException('contents.documents.recovery_conflict');
            return $document;
        });
        if ($document === null) return false;
        // Durable business intent precedes the native physical deletion.
        if (!$this->documents->delete($document->id)) {
            throw new \RuntimeException('contents.documents.deletion_incomplete');
        }
        $this->completePurge($upload,$document->id);
        return true;
    }

    /** Maintenance only: writers quiesced, correct volume independently verified.
     * Missing bytes require explicit independent confirmation.
     */
    public function resumeImagePurge(string $upload, bool $confirmedMissing = false): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $result = $this->inspect($upload);
        $row = $result['reservation'] ?? null;
        $id = $row['deleting_document_id'] ?? null;
        if (!is_string($id) || $row['document_id'] !== null) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $entry = $result['evidence'];
        if ($entry === null) {
            if (!$confirmedMissing) throw new \DomainException('contents.documents.recovery_conflict');
        } else {
            if ($entry['id'] !== $id || $entry['visibility'] !== DocumentVisibility::PRIVATE) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            if ($entry['phase'] === 'ready' && $entry['status'] === RecoveryStatus::VERIFIED) {
                if (!$this->documents->delete($id)) throw new \RuntimeException('contents.documents.deletion_incomplete');
            } elseif ($entry['phase'] === 'deletion' && $entry['status'] === RecoveryStatus::PRESENT) {
                $this->recovery->resumeDeletion($id);
            } elseif ($entry['phase'] === 'deletion' && $entry['status'] === RecoveryStatus::NOT_VISIBLE && $confirmedMissing) {
                $this->recovery->acknowledgeConfirmedMissingDeletion($id);
            } else {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
        }
        $this->completePurge($upload,$id);
    }

    private function completePurge(string $upload, string $id): void
    {
        if ($this->connection->executeStatement(
            'DELETE FROM symsvel_content_uploads WHERE id = ? AND deleting_document_id = ? AND document_id IS NULL',
            [$upload,$id],
        ) !== 1) throw new \RuntimeException('contents.documents.deletion_incomplete');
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

    /** Read-only maintenance inventory of interrupted image purges. */
    public function purgeIds(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 1000) throw new \InvalidArgumentException('contents.documents.invalid');
        if ($after !== null) self::folder($after);
        $query = $this->connection->createQueryBuilder()->select('id')->from('symsvel_content_uploads')
            ->where('deleting_document_id IS NOT NULL')->orderBy('id','ASC')->setMaxResults($limit);
        if ($after !== null) $query->andWhere('id > :after')->setParameter('after',$after);
        return $query->executeQuery()->fetchFirstColumn();
    }

    /** Keyset maintenance inventory, including incomplete reservations. */
    public function reservations(?string $after = null): array
    {
        if ($after !== null) {
            self::folder($after);
        }
        $query = $this->connection->createQueryBuilder()
            ->select('id', 'content_id', 'locale', 'document_id', 'deleting_document_id', 'created_at')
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
        if ($row === null || $row['deleting_document_id'] !== null) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        if ($row['document_id'] === $document->id) {
            return;
        }
        if ($row['document_id'] !== null || $this->connection->executeStatement(
            'UPDATE symsvel_content_uploads SET document_id = ? WHERE id = ? AND document_id IS NULL AND deleting_document_id IS NULL', [$document->id, $id],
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
