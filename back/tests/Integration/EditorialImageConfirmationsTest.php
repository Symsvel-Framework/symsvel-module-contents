<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Editorial\EditorialImageConfirmations;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageImportConfirmation;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePreflight;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Recovery\ImageGenerationRecovery;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class EditorialImageConfirmationsTest extends TestCase
{
    private Connection $connection;
    private ContentRepository $contents;
    private EditorialDocuments $documents;
    private EditorialImageConfirmations $confirmations;
    private string $root;
    private string $content;
    private string $upload;
    private const NOW = 1800000000;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->contents = new ContentRepository($this->connection);
        $this->root = sys_get_temp_dir().'/symsvel-confirmation-'.bin2hex(random_bytes(16));
        mkdir($this->root,0700);
        $storage = new LocalStorageOperator($this->root);
        $repository = new DocumentRepository($this->connection);
        $service = new DocumentService($repository,$storage,new StorageUrlResolver('https://cdn.example.test'));
        $this->documents = new EditorialDocuments($this->connection,$this->contents,$service,new DocumentRecovery($repository,$storage));
        $this->confirmations = new EditorialImageConfirmations($this->connection,$this->contents,$this->documents);
        $this->content = $this->contents->create('page');
        $this->contents->addLocale($this->content,'fr','page-'.$this->content);
        $this->contents->addLocale($this->content,'en','page-en-'.$this->content);
        $path = $this->root.'/fixture.png';
        file_put_contents($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uQAAAAASUVORK5CYII=',true));
        $this->upload = DatabaseFixture::legacyImage($this->connection,$this->documents,$this->content,'fr',new UploadedFile($path,'fixture.png','image/png',UPLOAD_ERR_OK,true));
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testActorOwnerExpiryAndSingleClaim(): void
    {
        $receipt = $this->receipt();
        $intent = $this->warning($receipt,self::NOW);
        $id = $intent['id'];
        self::assertSame(self::NOW+600,$intent['expiresAt']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$id);
        $this->reject(fn ()=>$this->confirmations->reserve(43,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW));
        $this->reject(fn ()=>$this->confirmations->claim($id,43,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,self::NOW));
        $this->reject(fn ()=>$this->confirmations->claim($id,42,$this->content,'en',$this->upload,ImageUsage::Gallery,true,self::NOW));
        $this->reject(fn ()=>$this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Cover,true,self::NOW));
        $this->reject(fn ()=>$this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,false,self::NOW));
        $this->reject(fn ()=>$this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,$intent['expiresAt']));
        $this->reject(fn ()=>$this->confirmations->cancel($id,43,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW));
        self::assertEquals($receipt,$this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,self::NOW+1));
        $this->reject(fn ()=>$this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,self::NOW+2));
        $this->reject(fn ()=>$this->confirmations->cancel($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW+2));
        self::assertSame('claimed',$this->connection->fetchOne('SELECT state FROM symsvel_content_image_confirmations WHERE id = ?',[$id]));
        self::assertNotNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
    }

    public function testExpiredPendingCancellationAndNewIntent(): void
    {
        $receipt = $this->receipt();
        $first = $this->warning($receipt,self::NOW);
        $this->confirmations->cancel($first['id'],42,$this->content,'fr',$this->upload,ImageUsage::Gallery,$first['expiresAt']);
        self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_image_confirmations'));
        $next = $this->warning($receipt,$first['expiresAt']);
        self::assertNotSame($first['id'],$next['id']);
        $this->reject(fn ()=>$this->confirmations->claim($first['id'],42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,$first['expiresAt']));
        self::assertNotNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
    }

    public function testDirectAndConfirmedBindingsProtectExactGeneration(): void
    {
        $document = $this->documents->ownedDocument($this->content,'fr',$this->upload);
        $native = new ImageGenerationRepository($this->connection);
        $coverId = $this->confirmations->reserve(42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        $this->reject(fn ()=>$this->confirmations->complete($coverId,42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW));
        $this->reject(fn ()=>$this->documents->purgeImage($this->content,'fr',$this->upload));
        $cover = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Cover,1,1,false,[],generationId:$coverId);
        $native->reserve($cover);
        $this->reject(fn ()=>$this->confirmations->complete($coverId,42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW));
        $native->promoteVerified($cover);
        $this->reject(fn ()=>$this->confirmations->complete($coverId,43,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW));
        // Simulate process interruption after native promotion, before
        // business binding. A fallback generation needs no derivative bytes.
        $recovery = new ImageGenerationRecovery(new DocumentRepository($this->connection),$native,new LocalStorageOperator($this->root));
        self::assertSame([$coverId],$this->confirmations->attemptIds());
        self::assertEquals($cover,$this->confirmations->recoverReady($coverId,$recovery,self::NOW+1));
        self::assertSame($coverId,$this->confirmations->bindingId($this->upload,ImageUsage::Cover));
        self::assertSame([],$this->confirmations->attemptIds());
        $this->reject(fn ()=>$this->confirmations->reserve(42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW));
        $this->reject(fn ()=>$this->confirmations->recoverReady($coverId,$recovery,self::NOW+1));

        $receipt = $this->receipt();
        $intent = $this->warning($receipt,self::NOW);
        $id = $intent['id'];
        $this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,self::NOW+1);
        $gallery = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Gallery,1,1,true,[],generationId:$id);
        $native->reserve($gallery);
        $native->promoteVerified($gallery);
        self::assertEquals($gallery,$this->confirmations->complete($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW+2));
        self::assertSame($id,$this->confirmations->bindingId($this->upload,ImageUsage::Gallery));
        self::assertSame([],$this->confirmations->attemptIds());
        foreach ([$cover,$gallery] as $generation) {
            try {
                $native->retireReady($generation);
                self::fail('Business FK must protect the generation.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertEquals($generation,$native->find($generation->id));
            }
        }
        self::assertTrue($this->documents->purgeImage($this->content,'fr',$this->upload));
        self::assertNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        self::assertNull($native->find($coverId));
        self::assertNull($native->find($id));
        self::assertSame([],$this->documents->purgeIds());
    }

    public function testGroupedPurgeRollsBackForUnlistedGenerationAndProtectsOfficialHistory(): void
    {
        $document = $this->documents->ownedDocument($this->content,'fr',$this->upload);
        $native = new ImageGenerationRepository($this->connection);
        $repository = new DocumentRepository($this->connection);
        $storage = new LocalStorageOperator($this->root);
        $recovery = new DocumentRecovery($repository,$storage);
        $id = $this->confirmations->reserve(42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        // Byte-level metadata fixture; raster qualification is in Documents.
        $bytes = 'synthetic cover bytes';
        $stream = tmpfile();
        fwrite($stream,$bytes);
        $output = new PreparedUpload($stream,'cover.png','image/png','png',strlen($bytes),hash('sha256',$bytes));
        try {
            $cover = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Cover,3840,960,false,['cover'=>$output],generationId:$id);
            (new ImageGenerationWriter($repository,$native,$storage))->store($cover,['cover'=>$output]);
        } finally {
            $output->close();
        }
        $this->confirmations->complete($id,42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        $derivative = $cover->outputs['cover'];

        // An unbound generation (even without output bytes) prevents
        // deletion of the original and restores all business metadata.
        $extra = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('b',64),ImageUsage::Cover,1,1,false,[]);
        $native->reserve($extra);
        try {
            $this->documents->prepareImagePurge($this->content,'fr',$this->upload);
            self::fail('Unlisted generation must prevent purge.');
        } catch (\DomainException $error) {
            self::assertSame('contents.documents.referenced',$error->getMessage());
        }
        self::assertEquals($cover,$native->find($id));
        self::assertSame($id,$this->confirmations->bindingId($this->upload,ImageUsage::Cover));
        self::assertSame([],$recovery->deletionIds());
        self::assertNotNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        $native->abandonPending($extra);

        // Official history protects the exact upload and its binding.
        $this->contents->setRevisionMode($this->content,true,0);
        $this->contents->saveAndPublish($this->content,'fr',0,'Live','Body',cover:$this->upload);
        $this->contents->saveAndPublish($this->content,'fr',2,'Removed','Body',cover:null);
        try {
            $this->documents->prepareImagePurge($this->content,'fr',$this->upload);
            self::fail('Official history must retain image.');
        } catch (\DomainException $error) {
            self::assertSame('contents.documents.referenced',$error->getMessage());
        }
        self::assertEquals($cover,$native->find($id));
        self::assertSame([],$recovery->deletionIds());
    }

    public function testGroupedPurgeReconcilesEachMissingFileIndependently(): void
    {
        $document = $this->documents->ownedDocument($this->content,'fr',$this->upload);
        $native = new ImageGenerationRepository($this->connection);
        $repository = new DocumentRepository($this->connection);
        $storage = new LocalStorageOperator($this->root);
        $recovery = new DocumentRecovery($repository,$storage);
        $id = $this->confirmations->reserve(42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        $bytes = 'synthetic cover bytes';
        $stream = tmpfile();
        fwrite($stream,$bytes);
        $output = new PreparedUpload($stream,'cover.png','image/png','png',strlen($bytes),hash('sha256',$bytes));
        try {
            $cover = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Cover,3840,960,false,['cover'=>$output],generationId:$id);
            (new ImageGenerationWriter($repository,$native,$storage))->store($cover,['cover'=>$output]);
        } finally {
            $output->close();
        }
        $this->confirmations->complete($id,42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        $derivative = $cover->outputs['cover'];
        $ids = $this->documents->prepareImagePurge($this->content,'fr',$this->upload);
        self::assertSame([$derivative->id,$document->id],$ids);
        self::assertNull($native->find($id));
        self::assertNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        self::assertSame([$this->upload],$this->documents->purgeIds());
        $this->reject(fn ()=>$this->documents->purgeImage($this->content,'fr',$this->upload));
        $service = new DocumentService($repository,$storage,new StorageUrlResolver('https://cdn.example.test'));
        // Simulate process death after unlink but before either acknowledgement.
        $service->deletePreparedBytes($repository->findDeletion($derivative->id));
        self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspectDeletion($derivative->id));
        self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectDeletion($document->id));
        self::assertSame([
            ['id'=>$derivative->id,'status'=>RecoveryStatus::NOT_VISIBLE],
            ['id'=>$document->id,'status'=>RecoveryStatus::PRESENT],
        ],$this->documents->inspect($this->upload)['groupedDeletions']);
        $this->reject(fn ()=>$this->documents->resumeImagePurge($this->upload,true));
        $this->reject(fn ()=>$this->documents->resumeGroupedImagePurge($this->upload));
        $this->reject(fn ()=>$this->documents->resumeGroupedImagePurge($this->upload,[$document->id]));
        self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectDeletion($document->id));
        $this->documents->resumeGroupedImagePurge($this->upload,[$derivative->id]);
        self::assertSame([],$recovery->deletionIds());
        self::assertSame([],$this->documents->purgeIds());
        self::assertNull($this->documents->inspect($this->upload));
        self::assertFileDoesNotExist($this->root.'/private/'.$document->storageKey);
        self::assertFileDoesNotExist($this->root.'/private/'.$derivative->storageKey);
    }

    public function testPreparingImageIsHiddenUntilExpectedGenerationIsBound(): void
    {
        $legacy = $this->upload;
        $hidden = $this->newPreparingUpload(ImageUsage::Cover);
        $document = $this->documents->ownedOriginal($this->content,'fr',$hidden);
        self::assertNotNull($document);
        self::assertNull($this->documents->ownedDocument($this->content,'fr',$hidden));
        self::assertNull($this->documents->ownedOriginal($this->content,'en',$hidden));
        self::assertSame([$legacy],array_column($this->documents->available($this->content,'fr'),'id'));
        $this->assertNotSelectable($hidden);
        $this->reject(fn ()=>$this->confirmations->reserve(42,$this->content,'fr',$hidden,ImageUsage::Gallery,self::NOW));
        $id = $this->confirmations->reserve(42,$this->content,'fr',$hidden,ImageUsage::Cover,self::NOW);
        $native = new ImageGenerationRepository($this->connection);
        $cover = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Cover,1,1,false,[],generationId:$id);
        $native->reserve($cover);
        $native->promoteVerified($cover);
        // Native readiness alone must never expose an unbound upload.
        $this->assertNotSelectable($hidden);
        self::assertNull($this->documents->ownedDocument($this->content,'fr',$hidden));
        $this->confirmations->complete($id,42,$this->content,'fr',$hidden,ImageUsage::Cover,self::NOW+1);
        self::assertEquals($document,$this->documents->ownedDocument($this->content,'fr',$hidden));
        self::assertSame(1,$this->contents->saveDraft($this->content,'fr',0,'Ready','Body',cover:$hidden));
        self::assertSame($hidden,$this->contents->coverId($this->content,'fr',1));
        // Later preparation of another usage must not hide an existing
        // published or draft reference to the original.
        $this->confirmations->reserve(42,$this->content,'fr',$hidden,ImageUsage::Gallery,self::NOW+2);
        self::assertEquals($document,$this->documents->ownedDocument($this->content,'fr',$hidden));
        self::assertSame($hidden,$this->contents->cover($this->content,'fr',1)['id']);
    }

    public function testManagedImageRoleSwitchRequiresExactReadyGenerationAndKeepsHistory(): void
    {
        $legacy = $this->upload;
        $hidden = $this->newPreparingUpload(ImageUsage::Cover);
        $document = $this->documents->ownedOriginal($this->content,'fr',$hidden);
        $native = new ImageGenerationRepository($this->connection);
        $coverId = $this->confirmations->reserve(42,$this->content,'fr',$hidden,ImageUsage::Cover,self::NOW);
        $cover = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Cover,1,1,false,[],generationId:$coverId);
        $native->reserve($cover);
        $native->promoteVerified($cover);
        $this->confirmations->complete($coverId,42,$this->content,'fr',$hidden,ImageUsage::Cover,self::NOW+1);
        $this->contents->setRevisionMode($this->content,true,0);
        self::assertSame(2,$this->contents->saveAndPublish($this->content,'fr',0,'Cover','Body',attachments:[$legacy],cover:$hidden));
        self::assertSame($coverId,$this->contents->revisionImageGenerationId($this->content,'fr',1,$hidden,ImageUsage::Cover));
        self::assertNull($this->contents->revisionImageGenerationId($this->content,'fr',1,$legacy,ImageUsage::Gallery));

        $switch = fn ()=>$this->contents->saveAndPublish($this->content,'fr',2,'Gallery','Body',attachments:[$hidden],cover:null);
        $this->reject($switch);
        self::assertSame(2,$this->contents->state($this->content,'fr')['generation']);

        $this->upload = $hidden;
        $receipt = $this->receipt();
        $intent = $this->warning($receipt,self::NOW+2);
        $this->reject($switch);
        $this->confirmations->claim($intent['id'],42,$this->content,'fr',$hidden,ImageUsage::Gallery,true,self::NOW+3);
        $gallery = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Gallery,1,1,true,[],generationId:$intent['id']);
        $native->reserve($gallery);
        $native->promoteVerified($gallery);
        $this->reject($switch);
        self::assertSame(2,$this->contents->state($this->content,'fr')['generation']);
        self::assertSame($coverId,$this->contents->revisionImageGenerationId($this->content,'fr',1,$hidden,ImageUsage::Cover));
        $this->confirmations->complete($intent['id'],42,$this->content,'fr',$hidden,ImageUsage::Gallery,self::NOW+4);
        self::assertSame(4,$switch());
        self::assertSame($intent['id'],$this->contents->revisionImageGenerationId($this->content,'fr',3,$hidden,ImageUsage::Gallery));
        self::assertSame($coverId,$this->contents->revisionImageGenerationId($this->content,'fr',1,$hidden,ImageUsage::Cover));
        self::assertNull($this->contents->revisionImageGenerationId($this->content,'fr',3,$hidden,ImageUsage::Cover));

        // The historical generation is protected even if the current
        // business binding is detached by a future maintenance operation.
        try {
            $this->connection->transactional(function () use ($native,$cover,$hidden): void {
                $this->connection->delete('symsvel_content_image_generations',['upload_id'=>$hidden,'image_usage'=>'cover']);
                // Direct FK check inside transaction (native retirement
                // itself requires an independent transaction).
                $this->connection->delete('symsvel_image_generations',['id'=>$cover->id]);
            });
            self::fail('Historical generation must be protected.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame($coverId,$this->confirmations->bindingId($hidden,ImageUsage::Cover));
            self::assertEquals($cover,$native->find($coverId));
        }
    }

    public function testCancelledWarningDoesNotExposePreparingImage(): void
    {
        $this->upload = $this->newPreparingUpload(ImageUsage::Gallery);
        $document = $this->documents->ownedOriginal($this->content,'fr',$this->upload);
        $receipt = $this->receipt();
        $intent = $this->warning($receipt,self::NOW);
        $this->assertNotSelectable($this->upload);
        $this->confirmations->cancel($intent['id'],42,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW+1);
        self::assertNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        $this->assertNotSelectable($this->upload);
        self::assertTrue($this->documents->purgeImage($this->content,'fr',$this->upload));
        self::assertFileDoesNotExist($this->root.'/private/'.$document->storageKey);
    }

    public function testConfirmedPreparingGalleryBecomesAvailableOnlyAfterBinding(): void
    {
        $this->upload = $this->newPreparingUpload(ImageUsage::Gallery);
        $document = $this->documents->ownedOriginal($this->content,'fr',$this->upload);
        $receipt = $this->receipt();
        $intent = $this->warning($receipt,self::NOW);
        $id = $intent['id'];
        $this->confirmations->claim($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,self::NOW+1);
        $this->assertNotSelectable($this->upload);
        $native = new ImageGenerationRepository($this->connection);
        $gallery = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Gallery,1,1,true,[],generationId:$id);
        $native->reserve($gallery);
        $native->promoteVerified($gallery);
        $this->assertNotSelectable($this->upload);
        $this->confirmations->complete($id,42,$this->content,'fr',$this->upload,ImageUsage::Gallery,self::NOW+2);
        self::assertEquals($document,$this->documents->ownedDocument($this->content,'fr',$this->upload));
        self::assertSame(1,$this->contents->saveDraft($this->content,'fr',0,'Ready','Body',attachments:[$this->upload]));
        self::assertSame([$this->upload],$this->contents->attachmentIds($this->content,'fr',1));
    }

    private function newPreparingUpload(ImageUsage $usage): string
    {
        $path = tempnam($this->root,'preparing-');
        file_put_contents($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uQAAAAASUVORK5CYII=',true));
        return $this->documents->uploadForImage($this->content,'fr',new UploadedFile($path,'fixture.png','image/png',UPLOAD_ERR_OK,true),$usage);
    }

    private function assertNotSelectable(string $upload): void
    {
        foreach ([['attachments'=>[$upload]],['cover'=>$upload]] as $selection) {
            try {
                $this->contents->saveDraft($this->content,'fr',0,'Hidden','Body',...$selection);
                self::fail('A preparing upload cannot enter a revision.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('contents.documents.invalid',$error->getMessage());
            }
            self::assertSame(0,$this->contents->state($this->content,'fr')['generation']);
        }
    }

    public function testWrongUsageDoesNotConsumeAttempt(): void
    {
        $document = $this->documents->ownedDocument($this->content,'fr',$this->upload);
        $native = new ImageGenerationRepository($this->connection);
        $id = $this->confirmations->reserve(42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW);
        $wrong = ImageGeneration::prepare($document,new ImagePolicy(),str_repeat('a',64),ImageUsage::Gallery,1,1,true,[],generationId:$id);
        $native->reserve($wrong);
        $native->promoteVerified($wrong);
        $this->reject(fn ()=>$this->confirmations->complete($id,42,$this->content,'fr',$this->upload,ImageUsage::Cover,self::NOW));
        self::assertSame([$id],$this->confirmations->attemptIds());
        self::assertNull($this->confirmations->bindingId($this->upload,ImageUsage::Cover));
    }

    private function warning(ImageImportConfirmation $receipt,int $now): array
    {
        $id = $this->confirmations->reserve(42,$this->content,'fr',$this->upload,$receipt->usage,$now);
        return $this->confirmations->recordWarning($id,42,$this->content,'fr',$this->upload,$receipt,$now);
    }

    private function receipt(): ImageImportConfirmation
    {
        // Metadata fixture only; real raster qualification belongs to Documents.
        $document = $this->documents->ownedOriginal($this->content,'fr',$this->upload);
        $source = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',$document->size,$document->sha256);
        try {
            return ImageImportConfirmation::fromPreflight($document->id,ImagePreflight::forDimensions(
                $source,new ImagePolicy(),str_repeat('a',64),new ImageDecodeBudget(4_000_000,128*1024*1024),
                1048576,ImageUsage::Gallery,1,1,
            ));
        } finally {
            $source->close();
        }
    }

    private function reject(callable $work): void
    {
        try {
            $work();
            self::fail('Expected confirmation conflict.');
        } catch (\DomainException $error) {
            self::assertSame('contents.documents.recovery_conflict',$error->getMessage());
        }
    }
}
