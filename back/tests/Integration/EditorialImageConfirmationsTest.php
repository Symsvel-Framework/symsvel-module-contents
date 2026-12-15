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
        $this->upload = $this->documents->upload($this->content,'fr',new UploadedFile($path,'fixture.png','image/png',UPLOAD_ERR_OK,true));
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
        $this->reject(fn ()=>$this->documents->purgeImage($this->content,'fr',$this->upload));
        self::assertNotNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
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
        $document = $this->documents->ownedDocument($this->content,'fr',$this->upload);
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
