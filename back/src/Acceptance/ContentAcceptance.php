<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Acceptance;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Editorial\FaqItems;
use SymSvel\Module\Contents\Editorial\ImageMetadata;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;

/**
 * Trusted business service, not an HTTP authorization boundary.
 * Callers authenticate/authorize the subject and display the exact current
 * official version before asking for explicit acceptance.
 */
final readonly class ContentAcceptance
{
    public function __construct(
        private Connection $connection,
        private ContentRepository $contents,
        private EditorialHtml $html,
        private DocumentService $documents,
    ) {}

    /** One immutable proof per subject, identity, exact language and official version. */
    public function accept(AcceptanceSubject $subject, string $id, string $locale, int $version, bool $accepted): array
    {
        self::validate($id, $locale, $version);
        if (!$accepted) {
            throw new \InvalidArgumentException('contents.acceptance.invalid');
        }
        // Start a fresh snapshot after acquiring the write locks. Do not join
        // an outer transaction that may already hold a stale read snapshot.
        if ($this->connection->isTransactionActive() || !$this->connection->isAutoCommit()) {
            throw new \LogicException('contents.acceptance.active_transaction');
        }

        return $this->connection->transactional(function () use ($subject, $id, $locale, $version): array {
            // Same lock order as publication: locale first, identity second.
            // No-op writes take row/write locks without advancing editorial CAS.
            // Affected-row counts differ for no-op writes across SQL engines.
            $this->connection->executeStatement(
                'UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?',
                [$id, $locale],
            );
            $this->connection->executeStatement(
                'UPDATE symsvel_contents SET revision_generation = revision_generation WHERE id = ?', [$id],
            );
            $row = $this->connection->fetchAssociative(
                'SELECT c.kind, c.revision AS revision_mode, v.revision, v.published_at, r.title, r.body, r.faq_items
                 FROM symsvel_contents c
                 JOIN symsvel_content_locales l ON l.content_id = c.id
                 JOIN symsvel_content_official_versions v ON v.content_id = l.content_id AND v.locale = l.locale AND v.revision = l.published_revision
                 JOIN symsvel_content_revisions r ON r.content_id = v.content_id AND r.locale = v.locale AND r.revision = v.revision
                 WHERE c.id = ? AND l.locale = ? AND v.version_number = ?
                 AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id)',
                [$id, $locale, $version],
            );
            if ($row === false || !in_array($row['revision_mode'], [true, 1, '1', 't', 'true'], true)) {
                throw new \DomainException('contents.acceptance.conflict');
            }
            $existing = $this->evidence($subject, $id, $locale, $version);
            if ($existing !== null) {
                return $existing;
            }

            $revision = (int) $row['revision'];
            $coverId = $this->contents->coverId($id, $locale, $revision);
            $attachments = [];
            foreach ($this->contents->attachmentIds($id, $locale, $revision) as $upload) {
                if ($upload !== $coverId) {
                    $attachments[] = $this->media($id, $locale, $upload, $revision);
                }
            }
            $snapshot = [
                'revision' => $revision,
                'published_at' => self::utc($row['published_at']),
                'kind' => $row['kind'],
                'title' => $row['title'],
                'body' => $this->html->sanitize($row['body']),
                'faq_items' => $row['kind'] === 'faq' ? FaqItems::decode($row['faq_items']) : null,
                'cover' => $coverId === null ? null : $this->media($id, $locale, $coverId, $revision),
                'attachments' => $attachments,
            ];
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $date = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $key = ['subject_key'=>$subject->key, 'content_id'=>$id, 'locale'=>$locale, 'version_number'=>$version];
            $this->connection->insert('symsvel_content_acceptances', $key + [
                'accepted_at'=>$date, 'snapshot'=>$json, 'snapshot_sha256'=>hash('sha256', $json),
            ], ['accepted_at'=>Types::DATETIME_IMMUTABLE]);

            return $this->evidence($subject, $id, $locale, $version)
                ?? throw new \LogicException('contents.acceptance.conflict');
        });
    }

    /** Holder-only keyset catalogue. New acceptances never invalidate existing cursors. */
    public function listEvidence(AcceptanceSubject $subject, ?string $after = null): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('content_id', 'locale', 'version_number', 'accepted_at', 'snapshot', 'snapshot_sha256')
            ->from('symsvel_content_acceptances')
            ->where('subject_key = :subject')->setParameter('subject', $subject->key)
            ->orderBy('content_id', 'ASC')->addOrderBy('locale', 'ASC')->addOrderBy('version_number', 'ASC')
            ->setMaxResults(51);
        if ($after !== null) {
            $parts = explode(':', $after);
            if (count($parts) !== 3 || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $parts[2])) {
                throw new \InvalidArgumentException('contents.acceptance.invalid');
            }
            [$id, $locale, $version] = $parts;
            self::validate($id, $locale, (int) $version);
            $query->andWhere('(content_id > :id OR (content_id = :id AND (locale > :locale OR (locale = :locale AND version_number > :version))))')
                ->setParameter('id', $id)->setParameter('locale', $locale)->setParameter('version', (int) $version);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();
        $items = [];
        foreach (array_slice($rows, 0, 50) as $row) {
            if (!hash_equals($row['snapshot_sha256'], hash('sha256', $row['snapshot']))) {
                throw new \RuntimeException('contents.acceptance.integrity');
            }
            $snapshot = json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR);
            $items[] = [
                'content_id'=>$row['content_id'], 'locale'=>$row['locale'], 'version_number'=>(int) $row['version_number'],
                'accepted_at'=>self::utc($row['accepted_at']), 'title'=>$snapshot['title'],
            ];
        }
        $last = $items === [] ? null : $items[array_key_last($items)];
        return ['items'=>$items, 'next'=>count($rows) > 50 && $last !== null ? $last['content_id'].':'.$last['locale'].':'.$last['version_number'] : null];
    }

    /** Exact holder-scoped historical proof, even after withdrawal/disable/trash. */
    public function evidence(AcceptanceSubject $subject, string $id, string $locale, int $version): ?array
    {
        self::validate($id, $locale, $version);
        $row = $this->connection->fetchAssociative(
            'SELECT accepted_at, snapshot, snapshot_sha256 FROM symsvel_content_acceptances
             WHERE subject_key = ? AND content_id = ? AND locale = ? AND version_number = ?',
            [$subject->key, $id, $locale, $version],
        );
        if ($row === false) {
            return null;
        }
        if (!hash_equals($row['snapshot_sha256'], hash('sha256', $row['snapshot']))) {
            throw new \RuntimeException('contents.acceptance.integrity');
        }
        return [
            'content_id'=>$id, 'locale'=>$locale, 'version_number'=>$version,
            'accepted_at'=>self::utc($row['accepted_at']), 'snapshot_sha256'=>$row['snapshot_sha256'],
            'snapshot'=>json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR),
        ];
    }

    /** Return verified private bytes only for a medium in the holder's proof. Caller closes stream. */
    public function openMedia(AcceptanceSubject $subject, string $id, string $locale, int $version, string $upload): mixed
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $upload)) {
            throw new \InvalidArgumentException('contents.acceptance.invalid');
        }
        $proof = $this->evidence($subject, $id, $locale, $version);
        if ($proof === null) {
            return null;
        }
        $snapshot = $proof['snapshot'];
        $revision = (int) $snapshot['revision'];
        foreach (array_filter([$snapshot['cover'], ...$snapshot['attachments']]) as $media) {
            if ($media['id'] !== $upload) {
                continue;
            }
            $current = $this->media($id, $locale, $upload, $revision);
            if ($current !== $media) {
                throw new \RuntimeException('contents.acceptance.integrity');
            }
            $documentId = $this->connection->fetchOne(
                'SELECT document_id FROM symsvel_content_uploads WHERE id = ? AND content_id = ? AND preparing_usage IS NULL',
                [$upload, $id],
            );
            $document = is_string($documentId) ? $this->documents->find($documentId) : null;
            if ($document === null || $document->visibility !== DocumentVisibility::PRIVATE
                || !hash_equals($media['sha256'], $document->sha256) || $document->size !== $media['size']) {
                throw new \RuntimeException('contents.acceptance.integrity');
            }
            $source = $this->documents->openRead($document->id);
            $buffer = fopen('php://temp', 'w+b');
            if ($buffer === false) {
                fclose($source);
                throw new \RuntimeException('contents.acceptance.integrity');
            }
            try {
                // At most the accepted size plus one byte; detect truncated/changed files.
                $size = stream_copy_to_stream($source, $buffer, $media['size'] + 1);
                rewind($buffer);
                $hash = hash_init('sha256');
                hash_update_stream($hash, $buffer);
                if ($size !== $media['size'] || !hash_equals($media['sha256'], hash_final($hash))) {
                    throw new \RuntimeException('contents.acceptance.integrity');
                }
                rewind($buffer);
                return $buffer;
            } catch (\Throwable $error) {
                fclose($buffer);
                throw $error;
            } finally {
                fclose($source);
            }
        }

        return null;
    }

    private function media(string $id, string $locale, string $upload, int $revision): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, d.original_name, d.mime_type, d.size, d.sha256
             FROM symsvel_content_uploads u JOIN symsvel_documents d ON d.id = u.document_id
             WHERE u.id = ? AND u.content_id = ? AND u.preparing_usage IS NULL AND d.visibility = ? AND d.state = ?',
            [$upload, $id, 'private', 'ready'],
        );
        if ($row === false || !preg_match('/\A[0-9a-f]{64}\z/D', $row['sha256'])
            || (int) $row['size'] < 0 || (int) $row['size'] > 10 * 1024 * 1024) {
            throw new \DomainException('contents.acceptance.integrity');
        }
        return ImageMetadata::present([
            'id'=>$row['id'], 'originalName'=>$row['original_name'], 'mimeType'=>$row['mime_type'],
            'size'=>(int) $row['size'], 'sha256'=>$row['sha256'],
        ], $this->contents->imageMetadata($id, $locale, $revision));
    }

    private static function validate(string $id, string $locale, int $version): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)
            || !preg_match('/\A[a-z]{2,4}(?:-[a-z0-9]{2,8})*\z/D', $locale)
            || strlen($locale) > 20 || $version < 1 || $version > 2147483647) {
            throw new \InvalidArgumentException('contents.acceptance.invalid');
        }
    }

    private static function utc(string $date): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}
