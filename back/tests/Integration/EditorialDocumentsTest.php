<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\DocumentDeletionException;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\UploadPolicy;

final class EditorialDocumentsTest extends TestCase
{
    private Connection $connection;
    private ContentRepository $contents;
    private DocumentService $documents;
    private EditorialDocuments $editorial;
    private string $root;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->contents = new ContentRepository($this->connection);
        $this->root = sys_get_temp_dir().'/symsvel-editorial-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $storage = new LocalStorageOperator($this->root);
        $repository = new DocumentRepository($this->connection);
        $this->documents = new DocumentService($repository, $storage, new StorageUrlResolver('https://cdn.example.test'));
        $this->editorial = new EditorialDocuments($this->connection, $this->contents, $this->documents, new DocumentRecovery($repository, $storage));
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
        if (isset($this->root) && is_dir($this->root)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->root);
        }
    }

    private function page(): string
    {
        $id = $this->contents->create('page');
        $this->contents->addLocale($id, 'fr', 'page-'.$id);
        return $id;
    }

    private function file(): UploadedFile
    {
        $path = tempnam($this->root, 'upload-');
        file_put_contents($path, 'Editorial document.');
        return new UploadedFile($path, 'notice.txt', 'text/plain', UPLOAD_ERR_OK, true);
    }

    public function testRevisionOwnershipHistoryAndRestrictiveDeletion(): void
    {
        $id = $this->page();
        $other = $this->page();
        $this->contents->addLocale($id, 'en', 'help');
        $upload = $this->editorial->upload($id, 'fr', $this->file());
        $record = $this->editorial->inspect($upload);
        self::assertSame(RecoveryStatus::VERIFIED, $record['evidence']['status']);
        $documentId = $record['reservation']['document_id'];
        self::assertSame(DocumentVisibility::PRIVATE, $this->documents->find($documentId)->visibility);
        self::assertSame([], $this->contents->attachmentIds($id, 'fr', 1));
        foreach ([[$other,'fr'],[$id,'en']] as [$owner,$locale]) {
            try {
                $this->contents->saveDraft($owner,$locale,0,'Wrong','Body',attachments:[$upload]);
                self::fail('Cross-owner attachment');
            } catch (\InvalidArgumentException) {
                self::assertSame(0,$this->contents->state($owner,$locale)['generation']);
            }
        }
        self::assertSame(1,$this->contents->saveDraft($id,'fr',0,'First','Body',attachments:[$upload]));
        $this->contents->publish($id,'fr',1,1);
        self::assertSame(3,$this->contents->saveDraft($id,'fr',2,'Second','Body'));
        self::assertSame([$upload],$this->contents->attachmentIds($id,'fr',3));
        self::assertSame(4,$this->contents->saveDraft($id,'fr',3,'Removed','Body',attachments:[]));
        self::assertSame([], $this->contents->attachmentIds($id,'fr',4));
        self::assertSame([$upload],$this->contents->attachmentIds($id,'fr',1));
        try {
            $this->documents->delete($documentId);
            self::fail('Referenced document must not be deleted');
        } catch (DocumentDeletionException) {
            self::assertNotNull($this->documents->find($documentId));
        }
    }

    public function testInterruptedReadyUploadCanBeExplicitlyAdoptedWithoutPublishing(): void
    {
        $id = $this->page();
        $upload = str_repeat('a',32);
        $this->connection->insert('symsvel_content_uploads',[
            'id'=>$upload,'content_id'=>$id,'locale'=>'fr','created_at'=>new \DateTimeImmutable('now',new \DateTimeZone('UTC')),
        ],['created_at'=>Types::DATETIME_IMMUTABLE]);
        self::assertNull($this->editorial->inspect($upload)['evidence']);
        $document = $this->documents->upload($this->file(),DocumentVisibility::PRIVATE,new UploadPolicy(1024,['text/plain'=>'txt']),'contents/uploads/'.$upload);
        self::assertSame($document->id,$this->editorial->inspect($upload)['evidence']['id']);
        try {
            $this->contents->saveDraft($id,'fr',0,'Not ready','Body',attachments:[$upload]);
            self::fail('Unbound reservation');
        } catch (\InvalidArgumentException) {
            self::assertSame(0,$this->contents->state($id,'fr')['generation']);
        }
        $this->editorial->recoverReady($upload);
        $this->editorial->recoverReady($upload);
        self::assertSame($document->id,$this->editorial->inspect($upload)['reservation']['document_id']);
        self::assertNull($this->contents->published($id,'fr'));
        self::assertSame(1,$this->contents->saveDraft($id,'fr',0,'Recovered','Body',attachments:[$upload]));
        self::assertSame([$upload],$this->contents->attachmentIds($id,'fr',1));
    }
}
