<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Editorial;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImageImportConfirmation;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerRejected;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;
use SymSvel\Module\Documents\Image\Settings\ImagePolicySettings;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;

/** Trusted synchronous orchestration. Controller owns authorization. */
final readonly class EditorialImageImports
{
    /** @param \Closure():ImageGenerationService $generationService */
    public function __construct(
        private EditorialDocuments $documents,
        private EditorialImageConfirmations $confirmations,
        private ImageGenerationRepository $generations,
        private ImagePolicySettings $settings,
        private \Closure $generationService,
    ) {}

    public function upload(int $actor,string $contentId,string $locale,UploadedFile $file,ImageUsage $usage): array
    {
        // Resolve trusted worker configuration before reserving an original.
        $engine = ($this->generationService)();
        $snapshot = $this->settings->snapshot();
        $upload = $this->documents->uploadForImage($contentId,$locale,$file,$usage,$snapshot['policy']->maxBytes);
        $original = $this->documents->ownedOriginal($contentId,$locale,$upload) ?? throw self::conflict();
        return $this->begin($actor,$contentId,$locale,$upload,$usage,$original,$engine,$snapshot);
    }

    /** Existing available upload only. Never start a hidden original by ID. */
    public function prepare(int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage): array
    {
        $original = $this->documents->ownedDocument($contentId,$locale,$upload) ?? throw self::conflict();
        $bound = $this->confirmations->bindingId($upload,$usage);
        if ($bound !== null) {
            $generation = $this->generations->find($bound);
            if ($generation === null || $generation->original != $original || $generation->usage !== $usage) {
                throw self::conflict();
            }
            return self::ready($upload,$original,$usage);
        }
        $engine = ($this->generationService)();
        $snapshot = $this->settings->snapshot();
        return $this->begin($actor,$contentId,$locale,$upload,$usage,$original,$engine,$snapshot);
    }

    private function begin(
        int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,
        Document $original,ImageGenerationService $engine,array $snapshot,
    ): array {
        $id = $this->confirmations->reserve($actor,$contentId,$locale,$upload,$usage,time());
        try {
            $result = $engine->begin($original->id,$snapshot['policy'],$snapshot['revision'],$usage,
                EditorialDocuments::MAX_UPLOAD_BYTES,$id);
        } catch (\Throwable $error) {
            $this->releaseIfDefinitive($error,$id,$actor,$contentId,$locale,$upload,$usage,'processing');
            throw $error;
        }
        if ($result instanceof ImageImportConfirmation) {
            $intent = $this->confirmations->recordWarning($id,$actor,$contentId,$locale,$upload,$result,time());
            return [
                'status'=>'confirmation_required','uploadId'=>$upload,'usage'=>$usage->value,
                'confirmationId'=>$intent['id'],'expiresAt'=>$intent['expiresAt'],
                'width'=>$result->width,'height'=>$result->height,'insufficient'=>$result->insufficient,
            ];
        }
        $this->confirmations->complete($id,$actor,$contentId,$locale,$upload,$usage,time());
        return self::ready($upload,$original,$usage);
    }

    public function confirm(int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,string $id): array
    {
        // Authorize in controller first; resolve config before claiming.
        $engine = ($this->generationService)();
        $snapshot = $this->settings->snapshot();
        $receipt = $this->confirmations->claim($id,$actor,$contentId,$locale,$upload,$usage,true,time());
        $original = $this->documents->ownedOriginal($contentId,$locale,$upload) ?? throw self::conflict();
        try {
            $engine->confirm($original->id,$snapshot['policy'],$snapshot['revision'],$usage,$receipt,true,
                EditorialDocuments::MAX_UPLOAD_BYTES,$id);
        } catch (\Throwable $error) {
            $this->releaseIfDefinitive($error,$id,$actor,$contentId,$locale,$upload,$usage,'claimed');
            throw $error;
        }
        $this->confirmations->complete($id,$actor,$contentId,$locale,$upload,$usage,time());
        return self::ready($upload,$original,$usage);
    }

    public function cancel(int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,string $id): array
    {
        $hidden = $this->confirmations->cancel($id,$actor,$contentId,$locale,$upload,$usage,time());
        if ($hidden && !$this->documents->purgeImage($contentId,$locale,$upload)) throw self::conflict();
        return ['status'=>'cancelled'];
    }

    private function releaseIfDefinitive(
        \Throwable $error,string $id,int $actor,string $contentId,string $locale,string $upload,ImageUsage $usage,string $state,
    ): void {
        // A canonical worker refusal or busy response is cleanly terminated
        // and its workspace removed by the native client. A known admission
        // InvalidArgumentException/DomainException occurs before reservation.
        // Never clear a generic runtime, timeout, storage or DB failure.
        $definitive = $error instanceof ImageWorkerRejected
            || ($error instanceof \RuntimeException && $error->getMessage() === 'documents.upload.image_processing_busy')
            || (($error instanceof \InvalidArgumentException || $error instanceof \DomainException)
                && ImageWorkerRejection::fromFailure($error) !== null);
        if (!$definitive) return;
        $hidden = $this->confirmations->releaseRejected($id,$actor,$contentId,$locale,$upload,$usage,$state,time());
        if ($hidden && !$this->documents->purgeImage($contentId,$locale,$upload)) throw self::conflict();
    }

    private static function ready(string $upload,Document $original,ImageUsage $usage): array
    {
        return ['status'=>'ready','usage'=>$usage->value,'document'=>[
            'id'=>$upload,'originalName'=>$original->originalName,'mimeType'=>$original->mimeType,
            'size'=>$original->size,'visibility'=>'private',
        ]];
    }

    private static function conflict(): \DomainException
    {
        return new \DomainException('contents.documents.recovery_conflict');
    }
}
