<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Recovery\DeletionIntent;
use SymSvel\Module\Documents\Image\ImageUsage;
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
    public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private Connection $connection,
        private ContentRepository $contents,
        private DocumentService $documents,
        private DocumentRecovery $recovery,
    ) {}

    /** A durable business reservation always precedes filesystem mutation. */
    public function upload(string $contentId, string $locale, UploadedFile $file): string
    {
        return $this->storeUpload($contentId,$locale,$file,null);
    }

    /**
     * @internal Initial image import, before invoking the generation service.
     * Reserve hidden state before native storage. Only completion of the
     * requested usage can make the upload available for editorial selection.
     */
    public function uploadForImage(string $contentId,string $locale,UploadedFile $file,ImageUsage $usage,?int $maxBytes = null): string
    {
        return $this->storeUpload($contentId,$locale,$file,$usage,$maxBytes);
    }

    private function storeUpload(string $contentId,string $locale,UploadedFile $file,?ImageUsage $usage,?int $maxBytes = null): string
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $policy = self::policy();
        if ($usage === null) {
            // Validate detected bytes before reserving an ID. Native storage
            // independently enforces this same allowlist on the prepared data.
            $policy = new UploadPolicy($policy->maxBytes,['application/pdf'=>'pdf','text/plain'=>'txt']);
            if (!$file->isValid() || $file->getSize() > $policy->maxBytes) {
                throw new \InvalidArgumentException('documents.upload.too_large');
            }
            $policy->extensionFor((new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname()) ?: '');
        } else {
            $policy = new UploadPolicy(min($policy->maxBytes,$maxBytes ?? $policy->maxBytes),array_intersect_key($policy->allowedTypes,array_flip(ContentRepository::COVER_TYPES)));
            if (!$file->isValid() || $file->getSize() > $policy->maxBytes) {
                throw new \InvalidArgumentException('documents.upload.too_large');
            }
        }
        $this->contents->state($contentId, $locale);
        $id = bin2hex(random_bytes(16));
        $this->connection->insert('symsvel_content_uploads', [
            'id' => $id, 'content_id' => $contentId, 'locale' => $locale,
            'preparing_usage' => $usage?->value,
            'variants_required' => $usage !== null,
            'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ], ['created_at' => Types::DATETIME_IMMUTABLE,'variants_required'=>Types::BOOLEAN]);

        // No blind deletion on failure. The exclusive folder identifies the
        // attempt even if the worker dies before recording the document ID.
        $document = $this->documents->upload($file, DocumentVisibility::PRIVATE, $policy, self::folder($id));
        $this->bind($id, $document);
        return $id;
    }

    /** Article-wide ready inventory; the requested editorial locale must exist. */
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
                    OR EXISTS (SELECT 1 FROM symsvel_content_image_confirmations ic WHERE ic.upload_id = u.id)
                    OR EXISTS (SELECT 1 FROM symsvel_content_image_generations b JOIN symsvel_content_public_projections p ON p.generation_id = b.generation_id WHERE b.upload_id = u.id)
                    THEN 0 ELSE 1 END AS can_purge')
            ->from('symsvel_content_uploads', 'u')
            ->innerJoin('u', 'symsvel_documents', 'd', 'd.id = u.document_id')
            ->where('u.content_id = :content AND d.visibility = :visibility AND d.state = :state AND u.preparing_usage IS NULL')
            ->setParameters(['content'=>$contentId,'visibility'=>'private','state'=>'ready'])
            ->orderBy('u.id', 'ASC')->setMaxResults(100);
        if ($after !== null) {
            $query->andWhere('u.id > :after')->setParameter('after', $after);
        }
        return array_map(self::presentation(...), $query->executeQuery()->fetchAllAssociative());
    }

    /** Access must be authorized by the caller, including revision membership for public reads. */
    public function ownedDocument(string $contentId, string $locale, string $upload): ?Document
    {
        return $this->findOwnedOriginal($contentId,$locale,$upload,false);
    }

    /**
     * @internal Trusted import/purge workflow only. This includes hidden
     * originals and is never an HTTP preview, download or access grant.
     */
    public function ownedOriginal(string $contentId,string $locale,string $upload): ?Document
    {
        return $this->findOwnedOriginal($contentId,$locale,$upload,true);
    }

    private function findOwnedOriginal(string $contentId,string $locale,string $upload,bool $includePreparing): ?Document
    {
        self::folder($upload);
        if ($this->contents->isTrashed($contentId)) return null;
        $row = $this->connection->fetchAssociative(
            'SELECT u.document_id,u.preparing_usage,u.locale FROM symsvel_content_uploads u
             WHERE u.id = ? AND u.content_id = ?
             AND EXISTS (SELECT 1 FROM symsvel_content_locales l WHERE l.content_id = u.content_id AND l.locale = ?)',
            [$upload, $contentId, $locale],
        );
        if ($row === false || $row['document_id'] === null || ($row['preparing_usage'] !== null && (!$includePreparing || $row['locale'] !== $locale))) {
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
        $ids = $this->prepareImagePurge($contentId,$locale,$upload);
        if ($ids === null) return false;
        // Only this fresh attempt owns online completion. No online replay
        // of a previously committed or partially completed attempt.
        foreach ($ids as $id) {
            $intent = $this->nextGroupedIntent($upload,$id);
            $this->documents->deletePreparedBytes($intent);
            $this->acknowledgeGroupedIntent($upload,$intent);
        }
        return true;
    }

    /**
     * @internal Trusted authorized caller only. Commit all metadata changes
     * and native intent correlations before touching any physical file.
     * @return list<string>|null
     */
    public function prepareImagePurge(string $contentId,string $locale,string $upload): ?array
    {
        self::folder($upload);
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        try {
            return $this->connection->transactional(function () use ($contentId,$locale,$upload): ?array {
                $this->connection->executeStatement(
                    'UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?',
                    [$contentId,$locale],
                );
                $this->connection->executeStatement(
                    'UPDATE symsvel_contents SET revision_generation = revision_generation WHERE id = ?', [$contentId],
                );
                $this->contents->state($contentId,$locale);
                $row = $this->reservation($upload);
                if ($row === null || $row['content_id'] !== $contentId) return null;
                if ($row['deleting_document_id'] !== null) throw new \DomainException('contents.documents.recovery_conflict');
                $document = $this->ownedOriginal($contentId,$locale,$upload);
                if ($document === null) return null;
                if (!in_array($document->mimeType, ContentRepository::COVER_TYPES, true)) {
                    throw new \InvalidArgumentException('contents.documents.invalid');
                }
                if ($this->connection->fetchOne('SELECT upload_id FROM symsvel_content_revision_documents WHERE upload_id = ?',[$upload]) !== false
                    || $this->connection->fetchOne('SELECT upload_id FROM symsvel_content_revision_covers WHERE upload_id = ?',[$upload]) !== false) {
                    throw new \DomainException('contents.documents.referenced');
                }
                if ($this->connection->fetchOne('SELECT id FROM symsvel_content_image_confirmations WHERE upload_id = ?',[$upload]) !== false) {
                    throw new \DomainException('contents.documents.recovery_conflict');
                }
                $generations = new ImageGenerationRepository($this->connection);
                $bindings = $this->connection->fetchAllAssociative(
                    'SELECT generation_id,image_usage FROM symsvel_content_image_generations WHERE upload_id = ? ORDER BY image_usage',[$upload],
                );
                $generationIds = [];
                foreach ($bindings as $binding) {
                    $generation = $generations->find($binding['generation_id']);
                    if ($generation === null || $generation->original != $document
                        || $generation->usage !== ImageUsage::tryFrom($binding['image_usage'])) {
                        throw new \DomainException('contents.documents.recovery_conflict');
                    }
                    $generationIds[] = $generation->id;
                    if ($this->connection->delete('symsvel_content_image_generations',[
                        'upload_id'=>$upload,'image_usage'=>$binding['image_usage'],'generation_id'=>$generation->id,
                    ]) !== 1) throw new \DomainException('contents.documents.recovery_conflict');
                }
                if ($this->connection->executeStatement(
                    'UPDATE symsvel_content_uploads SET deleting_document_id = document_id, document_id = NULL
                     WHERE id = ? AND content_id = ? AND document_id = ? AND deleting_document_id IS NULL',
                    [$upload,$contentId,$document->id],
                ) !== 1) throw new \DomainException('contents.documents.recovery_conflict');
                $ids = $generations->requestOriginalDeletionInTransaction($document,$generationIds);
                foreach ($ids as $position=>$id) {
                    $this->connection->insert('symsvel_content_image_deletions',[
                        'upload_id'=>$upload,'sort_order'=>$position,'document_id'=>$id,
                    ]);
                }
                return $ids;
            });
        } catch (ForeignKeyConstraintViolationException $error) {
            throw new \DomainException('contents.documents.referenced',0,$error);
        }
    }

    /** @return list<string> */
    private function groupedIds(string $upload): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT document_id FROM symsvel_content_image_deletions WHERE upload_id = ? ORDER BY sort_order',[$upload],
        );
    }

    private function nextGroupedIntent(string $upload,string $id): DeletionIntent
    {
        $row = $this->reservation($upload);
        $ids = $this->groupedIds($upload);
        $original = $row['deleting_document_id'] ?? null;
        if ($row === null || $row['document_id'] !== null || !is_string($original)
            || $ids === [] || count($ids) > 6 || $ids[0] !== $id || end($ids) !== $original) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $intent = (new DocumentRepository($this->connection))->findDeletion($id);
        if ($intent === null || $intent->visibility !== DocumentVisibility::PRIVATE) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $prefix = $id === $original
            ? preg_quote(self::folder($upload),'~').'/'
            : 'image-variants/'.preg_quote($original,'~').'/[a-f0-9]{32}/';
        if (!preg_match('~\A'.$prefix.preg_quote($id,'~').'\.[a-z0-9]{1,12}\z~D',$intent->storageKey)) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        return $intent;
    }

    private function acknowledgeGroupedIntent(string $upload,DeletionIntent $intent): void
    {
        $this->connection->transactional(function () use ($upload,$intent): void {
            if ($this->nextGroupedIntent($upload,$intent->id) != $intent
                || $this->connection->delete('symsvel_content_image_deletions',[
                    'upload_id'=>$upload,'document_id'=>$intent->id,
                ]) !== 1) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            (new DocumentRepository($this->connection))->completeDeletionIntentInTransaction($intent);
            if ($this->groupedIds($upload) === []) {
                $this->completePurge($upload,$intent->id);
            }
        });
    }

    /**
     * Maintenance only: writers quiesced, correct volume, exclusive access.
     * Missing bytes must be independently confirmed for each exact ID.
     * Never infer absence or use the legacy single-original boolean here.
     * @param list<string> $confirmedMissingIds
     */
    public function resumeGroupedImagePurge(string $upload,array $confirmedMissingIds = []): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        self::folder($upload);
        $ids = $this->groupedIds($upload);
        if ($ids === [] || !array_is_list($confirmedMissingIds)
            || count($confirmedMissingIds) > count($ids)) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        $confirmed = [];
        foreach ($confirmedMissingIds as $id) {
            if (!is_string($id) || !in_array($id,$ids,true) || isset($confirmed[$id])) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            $confirmed[$id] = true;
        }
        // Verify the whole absence decision before starting additional I/O.
        foreach ($ids as $id) {
            $status = $this->recovery->inspectDeletion($id);
            if ($status !== (isset($confirmed[$id]) ? RecoveryStatus::NOT_VISIBLE : RecoveryStatus::PRESENT)) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
        }
        foreach ($ids as $id) {
            $intent = $this->nextGroupedIntent($upload,$id);
            if (!isset($confirmed[$id])) {
                $this->documents->deletePreparedBytes($intent);
            } elseif ($this->recovery->inspectDeletion($id) !== RecoveryStatus::NOT_VISIBLE) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            $this->acknowledgeGroupedIntent($upload,$intent);
        }
    }

    /** Maintenance only: writers quiesced, correct volume independently verified.
     * Missing bytes require explicit independent confirmation.
     */
    public function resumeImagePurge(string $upload, bool $confirmedMissing = false): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        if ($this->groupedIds($upload) !== []) {
            if ($confirmedMissing) throw new \DomainException('contents.documents.recovery_conflict');
            $this->resumeGroupedImagePurge($upload);
            return;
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
        $result = ['reservation' => $row, 'evidence' => $this->recovery->inspectExclusiveFolder(self::folder($id))];
        $ids = $this->groupedIds($id);
        if ($ids !== []) {
            $result['groupedDeletions'] = [];
            foreach ($ids as $documentId) {
                $result['groupedDeletions'][] = ['id'=>$documentId,'status'=>$this->recovery->inspectDeletion($documentId)];
            }
        }
        return $result;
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
            ->select('id', 'content_id', 'locale', 'document_id', 'deleting_document_id', 'preparing_usage', 'created_at')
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
        return new UploadPolicy(self::MAX_UPLOAD_BYTES, [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
            'image/webp' => 'webp', 'image/avif' => 'avif', 'application/pdf' => 'pdf', 'text/plain' => 'txt',
        ]);
    }
}
