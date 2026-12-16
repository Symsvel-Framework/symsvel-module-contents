<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;

/** Read-only presentation of exact, already authorized published revision. */
final readonly class EditorialPublicImages
{
    public function __construct(private Connection $connection,private StorageUrlResolver $urls) {}

    /**
     * Caller MUST first obtain the page from ContentExposure for this scope.
     * Two bounded, indexed role queries; no storage I/O, worker, or fallback
     * to original bytes. Empty variants means managed but not available.
     */
    public function present(string $scope,array $page): array
    {
        foreach (['cover'=>'symsvel_content_revision_covers','gallery'=>'symsvel_content_revision_documents'] as $usage=>$table) {
            $rows=$this->connection->fetchAllAssociative(
                'SELECT r.upload_id, d.slot, f.id AS public_id, f.storage_key, f.mime_type
                 FROM '.$table.' r
                 JOIN symsvel_content_locales l ON l.content_id=r.content_id AND l.locale=r.locale AND l.published_revision=r.revision
                 JOIN symsvel_content_exposure e ON e.content_id=r.content_id AND e.scope=? AND e.visibility=?
                 JOIN symsvel_content_uploads u ON u.id=r.upload_id AND u.content_id=r.content_id
                 LEFT JOIN symsvel_content_public_destinations d ON d.scope=e.scope AND d.content_id=r.content_id
                    AND d.locale=r.locale AND d.revision=r.revision AND d.upload_id=r.upload_id AND d.image_usage=?
                 LEFT JOIN symsvel_content_public_projections p ON p.id=d.projection_id AND p.state=? AND p.ready_id=p.id
                    AND p.deletion_id IS NULL AND p.generation_id=r.generation_id
                 LEFT JOIN symsvel_image_public_projections n ON n.document_id=p.ready_id AND n.state=?
                    AND n.generation_id=p.generation_id AND n.slot=p.slot
                 LEFT JOIN symsvel_image_generations g ON g.id=n.generation_id AND g.state=? AND g.original_id=u.document_id AND g.image_usage=?
                 LEFT JOIN symsvel_documents f ON f.id=n.document_id AND g.id IS NOT NULL AND f.visibility=? AND f.state=?
                 WHERE r.content_id=? AND r.locale=? AND r.revision=? AND r.generation_id IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id=r.content_id)
                 ORDER BY r.upload_id,d.slot',
                [$scope,'public',$usage,'ready','ready','ready',$usage,'public','ready',$page['id'],$page['locale'],$page['revision']],
            );
            $variants=[];
            foreach ($rows as $row) {
                $variants[$row['upload_id']] ??= [];
                if ($row['public_id']===null || !in_array($row['slot'],['thumbnail','list','cover','modal'],true)
                    || !ImagePublicProjection::matchesPublicKey($row['public_id'],$row['storage_key'])
                    || $row['mime_type']!=='image/'.pathinfo($row['storage_key'],PATHINFO_EXTENSION)) continue;
                $variants[$row['upload_id']][$row['slot']]=$this->urls->publicUrl($row['storage_key']);
            }
            if ($usage==='cover') {
                if ($page['cover']!==null && array_key_exists($page['cover']['id'],$variants)) {
                    $page['cover']['variants']=(object)$variants[$page['cover']['id']];
                }
            } else {
                foreach ($page['attachments'] as &$item) {
                    if (array_key_exists($item['id'],$variants)) $item['variants']=(object)$variants[$item['id']];
                }
                unset($item);
            }
        }
        return $page;
    }
}
