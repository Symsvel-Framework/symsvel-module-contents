<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Acceptance\AcceptanceSubject;
use SymSvel\Module\Contents\Acceptance\ContentAcceptance;
use DoctrineMigrations\Version20261209180000;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use SymSvel\Module\Contents\Acceptance\AcceptanceRequestSubject;
use SymSvel\Module\Contents\Controller\AppAcceptanceController;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Document;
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

    public function testAcceptanceEvidenceIsExplicitImmutableAndHolderScopedIncludingMedia(): void
    {
        $id = $this->page();
        $this->contents->addLocale($id, 'en', 'terms-en');
        $upload = $this->editorial->upload($id, 'fr', $this->file());
        $otherUpload = $this->editorial->upload($id, 'fr', $this->file());
        $service = new ContentAcceptance($this->connection, $this->contents, new EditorialHtml(), $this->documents);
        $holder = new AcceptanceSubject('app', 'user-42');
        $other = new AcceptanceSubject('app', 'user-43');
        $otherContext = new AcceptanceSubject('bo', 'user-42');
        $this->contents->saveAndPublish($id, 'fr', 0, 'First', '<p>Ordinary</p>', attachments:[$upload]);
        self::assertNull($service->evidence($holder, $id, 'fr', 1));
        try {
            $service->accept($holder, $id, 'fr', 1, true);
            self::fail('Ordinary publication cannot be accepted.');
        } catch (\DomainException $error) {
            self::assertSame('contents.acceptance.conflict', $error->getMessage());
        }
        $this->contents->setRevisionMode($id, true, $this->contents->revisionMode($id)['revision_generation']);
        $this->contents->publish($id, 'fr', 2, 1);
        try {
            $service->accept($holder, $id, 'fr', 1, false);
            self::fail('Explicit acceptance is required.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('contents.acceptance.invalid', $error->getMessage());
        }
        self::assertNull($service->evidence($holder, $id, 'fr', 1));
        $proof = $service->accept($holder, $id, 'fr', 1, true);
        self::assertSame(1, $proof['version_number']);
        self::assertSame(1, $proof['snapshot']['revision']);
        self::assertSame('<p>Ordinary</p>', $proof['snapshot']['body']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $proof['accepted_at']);
        self::assertSame($upload, $proof['snapshot']['attachments'][0]['id']);
        self::assertSame(hash('sha256', 'Editorial document.'), $proof['snapshot']['attachments'][0]['sha256']);
        self::assertSame($proof, $service->accept($holder, $id, 'fr', 1, true));
        self::assertSame(3, $this->contents->state($id, 'fr')['generation']);
        self::assertNull($service->evidence($other, $id, 'fr', 1));
        self::assertNull($service->evidence($otherContext, $id, 'fr', 1));
        self::assertNull($service->evidence($holder, $id, 'en', 1));
        self::assertNull($service->openMedia($other, $id, 'fr', 1, $upload));
        self::assertNull($service->openMedia($holder, $id, 'fr', 1, $otherUpload));

        $this->contents->saveAndPublish($id, 'fr', 3, 'Second', '<p>Updated</p>', attachments:[$otherUpload]);
        try {
            $service->accept($other, $id, 'fr', 1, true);
            self::fail('A superseded version cannot receive a new acceptance.');
        } catch (\DomainException $error) {
            self::assertSame('contents.acceptance.conflict', $error->getMessage());
        }
        $this->contents->setRevisionMode($id, false, $this->contents->revisionMode($id)['revision_generation'], true);
        try {
            $service->accept($holder, $id, 'fr', 2, true);
            self::fail('Disabled versioning cannot receive a new acceptance.');
        } catch (\DomainException $error) {
            self::assertSame('contents.acceptance.conflict', $error->getMessage());
        }
        $this->contents->unpublish($id, 'fr', 5, 4);
        $this->contents->delete($id, 'trash', null, $this->contents->structureGeneration());
        self::assertSame($proof, $service->evidence($holder, $id, 'fr', 1));
        self::assertNull($this->editorial->ownedDocument($id, 'fr', $upload));
        $stream = $service->openMedia($holder, $id, 'fr', 1, $upload);
        self::assertIsResource($stream);
        try {
            self::assertSame('Editorial document.', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
        $resolver = new class($holder) implements AcceptanceRequestSubject {
            public function __construct(public ?AcceptanceSubject $subject) {}
            public function resolve(Request $request): ?AcceptanceSubject { return $this->subject; }
        };
        $controller = new AppAcceptanceController($service, new NullLogger(), $resolver);
        $request = Request::create('/?subject_key='.$other->key);
        $list = $controller->index($request);
        self::assertSame(200, $list->getStatusCode());
        self::assertTrue($list->headers->hasCacheControlDirective('no-store'));
        $items = json_decode($list->getContent(), true)['data']['items'];
        self::assertSame([['content_id'=>$id,'locale'=>'fr','version_number'=>1,'accepted_at'=>$proof['accepted_at'],'title'=>'First']], $items);
        self::assertSame([], $service->listEvidence($holder, $id.':fr:1')['items']);
        self::assertSame(400, $controller->index(Request::create('/?after=invalid'))->getStatusCode());
        self::assertSame($proof, json_decode($controller->show($request,$id,'fr',1)->getContent(), true)['data']);
        $download = $controller->media($request,$id,'fr',1,$upload);
        self::assertSame(200, $download->getStatusCode());
        self::assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        self::assertTrue($download->headers->hasCacheControlDirective('no-store'));
        ob_start();
        try { $download->sendContent(); self::assertSame('Editorial document.', ob_get_contents()); }
        finally { ob_end_clean(); }
        self::assertSame(404, $controller->media($request,$id,'fr',1,$otherUpload)->getStatusCode());
        $resolver->subject = $other;
        self::assertSame([], json_decode($controller->index($request)->getContent(), true)['data']['items']);
        self::assertSame(404, $controller->show($request,$id,'fr',1)->getStatusCode());
        self::assertSame(404, $controller->media($request,$id,'fr',1,$upload)->getStatusCode());
        $resolver->subject = null;
        self::assertSame(401, $controller->index($request)->getStatusCode());
        self::assertSame(401, (new AppAcceptanceController($service,new NullLogger()))->index($request)->getStatusCode());
        $this->expectException(\Doctrine\Migrations\Exception\IrreversibleMigration::class);
        (new Version20261209180000($this->connection, new NullLogger()))->down($this->connection->createSchemaManager()->introspectSchema());
    }

    public function testImageMetadataIsUniqueAndVersionScopedIncludingAcceptanceEvidence(): void
    {
        $id = $this->page();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=', true);
        $make = function (string $name) use ($png, $id): string {
            $path = tempnam($this->root, 'image-');
            file_put_contents($path, $png);
            return $this->editorial->upload($id, 'fr', new UploadedFile($path, $name, 'image/png', UPLOAD_ERR_OK, true));
        };
        $first = $make('first.png');
        $second = $make('second.png');
        $text = $this->editorial->upload($id, 'fr', $this->file());
        $original = $this->editorial->ownedDocument($id, 'fr', $first);
        foreach ([
            [['id'=>$first,'name'=>'SECOND.PNG','alt'=>'Collision']],
            [['id'=>$text,'name'=>'text.png','alt'=>'Wrong MIME']],
            [['id'=>str_repeat('f',32),'name'=>'other.png','alt'=>'Wrong owner']],
            [['id'=>$first,'name'=>'../outside.png','alt'=>'Invalid']],
        ] as $invalid) {
            try {
                $this->contents->saveDraft($id,'fr',0,'Title','Body',attachments:[$second,$text],cover:$first,imageMetadata:$invalid);
                self::fail('Invalid image metadata must not be committed.');
            } catch (\InvalidArgumentException | \DomainException) {
                self::assertSame(0,$this->contents->state($id,'fr')['generation']);
            }
        }
        $metadata = [['id'=>$first,'name'=>'Illustration.png','alt'=>'Une illustration'],['id'=>$second,'name'=>'Galerie.png','alt'=>'']];
        $this->contents->setRevisionMode($id, true, $this->contents->revisionMode($id)['revision_generation']);
        self::assertSame(2,$this->contents->saveAndPublish($id,'fr',0,'First','Body',attachments:[$second],cover:$first,imageMetadata:$metadata));
        self::assertSame('first.png',$this->contents->cover($id,'fr',1)['originalName']);
        self::assertSame('Illustration.png',$this->contents->cover($id,'fr',1)['displayName']);
        self::assertSame('Une illustration',$this->contents->cover($id,'fr',1)['alt']);
        self::assertSame('Galerie.png',$this->contents->attachments($id,'fr',1)[0]['displayName']);
        $service = new ContentAcceptance($this->connection, $this->contents, new EditorialHtml(), $this->documents);
        $holder = new AcceptanceSubject('app', 'image-holder');
        $proof = $service->accept($holder,$id,'fr',1,true);
        self::assertSame('Illustration.png',$proof['snapshot']['cover']['displayName']);
        self::assertSame('Une illustration',$proof['snapshot']['cover']['alt']);
        self::assertSame(3,$this->contents->saveDraft($id,'fr',2,'Second','Body'));
        self::assertSame('Illustration.png',$this->contents->cover($id,'fr',3)['displayName']);
        $changed = [['id'=>$first,'name'=>'Nouveau.png','alt'=>'Nouveau texte']];
        self::assertSame(5,$this->contents->saveAndPublish($id,'fr',3,'Changed','Body',imageMetadata:$changed));
        self::assertSame('Nouveau.png',$this->contents->cover($id,'fr',4)['displayName']);
        self::assertSame('Illustration.png',$this->contents->cover($id,'fr',1)['displayName']);
        self::assertSame($original->storageKey,$this->editorial->ownedDocument($id,'fr',$first)->storageKey);
        self::assertSame($original->sha256,$this->editorial->ownedDocument($id,'fr',$first)->sha256);
        self::assertSame($proof,$service->evidence($holder,$id,'fr',1));
        $this->contents->unpublish($id,'fr',5,4);
        $this->contents->delete($id,'trash',null,$this->contents->structureGeneration());
        $stream = $service->openMedia($holder,$id,'fr',1,$first);
        try { self::assertSame($png,stream_get_contents($stream)); }
        finally { fclose($stream); }
    }

    public function testUnusedRasterPurgeAndRecoveryNeverRemoveReferencedImages(): void
    {
        $id = $this->page();
        $other = $this->page();
        $this->contents->addLocale($id,'en','other-language');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true);
        $make = function () use ($png,$id): string {
            $path = tempnam($this->root,'image-');
            file_put_contents($path,$png);
            return $this->editorial->upload($id,'fr',new UploadedFile($path,'image.png','image/png',UPLOAD_ERR_OK,true));
        };
        $unused=$make();$cover=$make();$gallery=$make();$interrupted=$make();
        $this->contents->setRevisionMode($id,true,0);
        $original=$this->editorial->ownedDocument($id,'fr',$unused);
        $this->contents->saveAndPublish($id,'fr',0,'Title','Body',attachments:[$gallery],cover:$cover);
        $this->contents->saveAndPublish($id,'fr',2,'Removed','Body',attachments:[],cover:null);
        $inventory=array_column($this->editorial->available($id,'fr'),'canPurge','id');
        self::assertTrue($inventory[$unused]);
        self::assertFalse($inventory[$cover]);
        self::assertFalse($inventory[$gallery]);
        self::assertFalse($this->editorial->purgeImage($other,'fr',$unused));
        self::assertEquals($original,$this->editorial->ownedDocument($id,'en',$unused));
        foreach ([$cover,$gallery] as $protected) {
            try {
                $this->editorial->purgeImage($id,'fr',$protected);
                self::fail('Historical media is protected.');
            } catch (\DomainException $error) {
                self::assertSame('contents.documents.referenced',$error->getMessage());
                self::assertNotNull($this->editorial->ownedDocument($id,'fr',$protected));
            }
        }
        self::assertTrue($this->editorial->purgeImage($id,'en',$unused));
        self::assertNull($this->editorial->inspect($unused));
        self::assertNull($this->documents->find($original->id));
        self::assertFileDoesNotExist($this->root.'/private/'.$original->storageKey);
        self::assertFalse($this->editorial->purgeImage($id,'fr',$unused));
        self::assertSame(4,$this->contents->state($id,'fr')['generation']);

        $pending=$this->editorial->ownedDocument($id,'fr',$interrupted);
        $this->connection->update('symsvel_content_uploads',['document_id'=>null,'deleting_document_id'=>$pending->id],['id'=>$interrupted]);
        self::assertNull($this->editorial->ownedDocument($id,'fr',$interrupted));
        try {
            $this->editorial->recoverReady($interrupted);
            self::fail('A deletion intent cannot be adopted as a new upload.');
        } catch (\DomainException $error) {
            self::assertSame('contents.documents.recovery_conflict',$error->getMessage());
        }
        try {
            $this->contents->saveDraft($id,'fr',4,'Invalid','Body',attachments:[$interrupted]);
            self::fail('An in-flight purge cannot be attached.');
        } catch (\InvalidArgumentException) {
            self::assertSame(4,$this->contents->state($id,'fr')['generation']);
        }
        self::assertSame([$interrupted],$this->editorial->purgeIds());
        self::assertSame([],$this->editorial->purgeIds(1,$interrupted));
        $this->editorial->resumeImagePurge($interrupted);
        self::assertSame([],$this->editorial->purgeIds());
        self::assertNull($this->editorial->inspect($interrupted));
        self::assertFileDoesNotExist($this->root.'/private/'.$pending->storageKey);
    }

    public function testOrdinaryMediaBecomesPurgeableOnlyAfterItsLastRetainedReferenceDisappears(): void
    {
        $id = $this->page();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true);
        $make = function () use ($id,$png): string {
            $path = tempnam($this->root,'image-');
            file_put_contents($path,$png);
            return $this->editorial->upload($id,'fr',new UploadedFile($path,'image.png','image/png',UPLOAD_ERR_OK,true));
        };
        $cover=$make();$trial=$make();$gallery=$make();
        $this->contents->saveAndPublish($id,'fr',0,'Live','Body',attachments:[$gallery],cover:$cover);
        $this->contents->saveDraft($id,'fr',2,'Trial','Body',attachments:[$trial],cover:null);
        $this->contents->saveDraft($id,'fr',3,'Removed','Body',attachments:[],cover:null);
        $inventory=array_column($this->editorial->available($id,'fr'),'canPurge','id');
        self::assertFalse($inventory[$cover]);
        self::assertFalse($inventory[$gallery]);
        self::assertTrue($inventory[$trial]);
        self::assertTrue($this->editorial->purgeImage($id,'fr',$trial));
        self::assertNotNull($this->editorial->ownedDocument($id,'fr',$cover));
        $this->contents->publish($id,'fr',4,4);
        self::assertNull($this->contents->revision($id,'fr',1));
        $inventory=array_column($this->editorial->available($id,'fr'),'canPurge','id');
        self::assertTrue($inventory[$cover]);
        self::assertTrue($inventory[$gallery]);
        self::assertTrue($this->editorial->purgeImage($id,'fr',$cover));
        self::assertTrue($this->editorial->purgeImage($id,'fr',$gallery));
        self::assertSame([],$this->editorial->available($id,'fr'));
        self::assertSame([4],array_column($this->contents->history($id,'fr'),'revision'));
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
        foreach ([[$other,'fr']] as [$owner,$locale]) {
            try {
                $this->contents->saveDraft($owner,$locale,0,'Wrong','Body',attachments:[$upload]);
                self::fail('Cross-owner attachment');
            } catch (\InvalidArgumentException) {
                self::assertSame(0,$this->contents->state($owner,$locale)['generation']);
            }
        }
        self::assertSame(1,$this->contents->saveDraft($id,'en',0,'English','Body',attachments:[$upload]));
        self::assertSame([$upload],$this->contents->attachmentIds($id,'en',1));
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

    public function testTranslationSharesMediaAndKeepsIndependentSelectionsAndAlternatives(): void
    {
        $id = $this->page();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true);
        $make = function (string $locale,string $name) use ($id,$png): string {
            $path = tempnam($this->root,'image-');
            file_put_contents($path,$png);
            return $this->editorial->upload($id,$locale,new UploadedFile($path,$name,'image/png',UPLOAD_ERR_OK,true));
        };
        $frCover=$make('fr','fr.png'); $first=$make('fr','one.png'); $second=$make('fr','two.png');
        $this->contents->saveAndPublish($id,'fr',0,'FR','Body',attachments:[$first,$second],cover:$frCover,
            imageMetadata:[['id'=>$first,'name'=>'One.png','alt'=>'Une photo']]);
        try {
            $this->contents->createTranslationDraft($id,'en','EN','Body','','',null,false,'fr',['locale'=>'fr','revision'=>9]);
            self::fail('Stale source revision must be refused.');
        } catch (\DomainException) {}
        $this->contents->createTranslationDraft($id,'en','EN','Body','','',null,false,'fr',['locale'=>'fr','revision'=>1]);
        self::assertSame($frCover,$this->contents->coverId($id,'en',1));
        self::assertSame([$first,$second],$this->contents->attachmentIds($id,'en',1));
        self::assertSame('',$this->contents->attachments($id,'en',1)[0]['alt']);
        self::assertSame('Une photo',$this->contents->attachments($id,'fr',1)[0]['alt']);
        self::assertEquals($this->editorial->ownedDocument($id,'fr',$first),$this->editorial->ownedDocument($id,'en',$first));
        $enCover=$make('en','en.png'); $extra=$make('en','extra.png');
        $this->contents->saveAndPublish($id,'en',1,'EN','Body',attachments:[$second,$first,$extra],cover:$enCover,
            imageMetadata:[['id'=>$first,'name'=>'One.png','alt'=>'A photo']]);
        self::assertSame([$first,$second],$this->contents->attachmentIds($id,'fr',1));
        self::assertSame([$second,$first,$extra],$this->contents->attachmentIds($id,'en',2));
        self::assertSame($frCover,$this->contents->coverId($id,'fr',1));
        self::assertSame($enCover,$this->contents->coverId($id,'en',2));
        self::assertSame('A photo',$this->contents->attachments($id,'en',2)[1]['alt']);
        self::assertCount(5,$this->editorial->available($id,'fr'));
        self::assertCount(5,$this->editorial->available($id,'en'));
        try {
            $this->editorial->purgeImage($id,'fr',$extra);
            self::fail('A reference in EN protects the shared file.');
        } catch (\DomainException $error) {
            self::assertSame('contents.documents.referenced',$error->getMessage());
        }
    }

    public function testTrashRevokesDocumentAccessAndRestorationPreservesTheReservation(): void
    {
        $id=$this->page();
        $upload=$this->editorial->upload($id,'fr',$this->file());
        $this->contents->saveDraft($id,'fr',0,'Title','Body',attachments:[$upload]);
        $this->contents->publish($id,'fr',1,1);
        $evidence=$this->editorial->inspect($upload);
        $this->contents->delete($id,'trash',null,$this->contents->structureGeneration());
        self::assertNull($this->editorial->ownedDocument($id,'fr',$upload));
        self::assertSame($evidence['reservation'],$this->editorial->inspect($upload)['reservation']);
        $this->contents->restoreTrash($id,$this->contents->structureGeneration());
        self::assertNotNull($this->editorial->ownedDocument($id,'fr',$upload));
        self::assertSame([$upload],$this->contents->attachmentIds($id,'fr',1));
        self::assertNull($this->contents->published($id,'fr'));
    }

    public function testRevisionMediaOrderIsImmutableAndRestorable(): void
    {
        $id=$this->page();
        $first=$this->editorial->upload($id,'fr',$this->file());
        $second=$this->editorial->upload($id,'fr',$this->file());
        $this->contents->saveDraft($id,'fr',0,'First','Body',attachments:[$first,$second]);
        $this->contents->publish($id,'fr',1,1);
        $this->contents->saveDraft($id,'fr',2,'Reordered','Body',attachments:[$second,$first]);
        self::assertSame([$second,$first],array_column($this->contents->attachments($id,'fr',3),'id'));
        self::assertSame([$first,$second],array_column($this->contents->attachments($id,'fr',1),'id'));
        self::assertSame(1,(int)$this->contents->published($id,'fr')['revision']);
        $this->contents->saveDraft($id,'fr',3,'Restored','Body',attachments:$this->contents->attachmentIds($id,'fr',1));
        self::assertSame([$first,$second],$this->contents->attachmentIds($id,'fr',4));
        self::assertSame([],$this->contents->attachmentIds($id,'fr',3));
        self::assertNull($this->contents->revision($id,'fr',3));
    }

    public function testInvalidUploadAndPendingEvidenceNeverBecomeRevisionAttachments(): void
    {
        $id = $this->page();
        $path = tempnam($this->root, 'upload-');
        file_put_contents($path, '<html><body>Not an allowed document</body></html>');
        try {
            $this->editorial->upload($id, 'fr', new UploadedFile($path, 'unsafe.html', 'text/html', UPLOAD_ERR_OK, true));
            self::fail('Unexpected HTML upload');
        } catch (\InvalidArgumentException) {
            $reservations = $this->editorial->reservations();
            self::assertCount(1, $reservations);
            self::assertNull($reservations[0]['document_id']);
            self::assertNull($this->editorial->inspect($reservations[0]['id'])['evidence']);
        }

        $upload = str_repeat('b', 32);
        $documentId = str_repeat('c', 32);
        $this->connection->insert('symsvel_content_uploads',[
            'id'=>$upload,'content_id'=>$id,'locale'=>'fr','created_at'=>new \DateTimeImmutable('now',new \DateTimeZone('UTC')),
        ],['created_at'=>Types::DATETIME_IMMUTABLE]);
        $document = new Document(
            $documentId, 'pending.txt', 'contents/uploads/'.$upload.'/'.$documentId.'.txt',
            'text/plain', 10, hash('sha256','0123456789'), DocumentVisibility::PRIVATE,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
        (new DocumentRepository($this->connection))->reserve($document);
        self::assertSame('pending', $this->editorial->inspect($upload)['evidence']['phase']);
        try {
            $this->editorial->recoverReady($upload);
            self::fail('Pending document must not be adopted');
        } catch (\DomainException) {
            self::assertNull($this->documents->find($documentId));
            self::assertNull($this->editorial->inspect($upload)['reservation']['document_id']);
        }
        try {
            $this->contents->saveDraft($id,'fr',0,'Not ready','Body',attachments:[$upload]);
            self::fail('Pending upload must not be attached');
        } catch (\InvalidArgumentException) {
            self::assertSame(0,$this->contents->state($id,'fr')['generation']);
        }
        self::assertNull($this->contents->published($id,'fr'));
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
