<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;

/**
 * @internal Read-only desired-state planning, not publication authority.
 * The future writer must retain durable destination/attempt evidence and
 * revalidate under exclusive editorial ownership before exposing bytes.
 * Never call the native publisher from this snapshot alone.
 */
final readonly class EditorialImageDestinations
{
    public function __construct(
        private ContentExposure $exposure,
        private ContentRepository $contents,
        private EditorialDocuments $documents,
        private ImageGenerationRepository $generations,
    ) {}

    /**
     * @return list<array{scope:string,contentId:string,locale:string,revision:int,uploadId:string,usage:string,generationId:string,slots:array<string,string>}>
     * Each requested slot maps to its native canonical public slot.
     * Disabled slots and historical references without a generation are omitted.
     * Scope is a destination, not a second physical image identity.
     */
    public function desired(string $scope,string $locale,string $id): array
    {
        $page = $this->exposure->byId($scope,$locale,$id);
        if ($page === null) return [];

        $result = [];
        $references = [];
        if ($page['cover'] !== null) {
            $references[] = [$page['cover']['id'],ImageUsage::Cover];
        }
        foreach ($page['attachments'] as $attachment) {
            $references[] = [$attachment['id'],ImageUsage::Gallery];
        }
        foreach ($references as [$upload,$usage]) {
            $generationId = $this->contents->revisionImageGenerationId($id,$locale,$page['revision'],$upload,$usage);
            if ($generationId === null) continue;
            $generation = $this->generations->find($generationId);
            $original = $this->documents->ownedDocument($id,$locale,$upload);
            if ($generation === null || $original === null || $generation->original != $original || $generation->usage !== $usage) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            $slots = [];
            foreach ($generation->plan->variants as $slot=>$variant) {
                if ($variant['mode'] !== 'disabled') {
                    $slots[$slot] = ImagePublicProjection::canonicalSlot($generation,$slot);
                }
            }
            if ($slots === []) continue;
            $result[] = [
                'scope'=>$scope,'contentId'=>$id,'locale'=>$locale,'revision'=>$page['revision'],
                'uploadId'=>$upload,'usage'=>$usage->value,'generationId'=>$generationId,'slots'=>$slots,
            ];
        }
        return $result;
    }
}
