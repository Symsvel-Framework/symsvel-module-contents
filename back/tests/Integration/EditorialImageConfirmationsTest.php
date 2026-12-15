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
        $intent = $this->confirmations->issue(42,$this->content,'fr',$this->upload,$receipt,self::NOW);
        $id = $intent['id'];
        self::assertSame(self::NOW+600,$intent['expiresAt']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$id);
        $this->reject(fn ()=>$this->confirmations->issue(43,$this->content,'fr',$this->upload,$receipt,self::NOW));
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
        $first = $this->confirmations->issue(42,$this->content,'fr',$this->upload,$receipt,self::NOW);
        $this->confirmations->cancel($first['id'],42,$this->content,'fr',$this->upload,ImageUsage::Gallery,$first['expiresAt']);
        self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_image_confirmations'));
        $next = $this->confirmations->issue(42,$this->content,'fr',$this->upload,$receipt,$first['expiresAt']);
        self::assertNotSame($first['id'],$next['id']);
        $this->reject(fn ()=>$this->confirmations->claim($first['id'],42,$this->content,'fr',$this->upload,ImageUsage::Gallery,true,$first['expiresAt']));
        self::assertNotNull($this->documents->ownedDocument($this->content,'fr',$this->upload));
        self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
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
