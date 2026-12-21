<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Psr\Log\NullLogger;
use SymSvel\Module\Contents\Controller\ContentsDocumentsController;
use SymSvel\Module\Contents\Controller\ContentsImagesController;
use SymSvel\Module\Contents\Editorial\EditorialImageImports;
use SymSvel\Module\Contents\Editorial\EditorialImageConfirmations;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Image\ImageWorkerClient;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;
use SymSvel\Module\Documents\Image\Settings\ImagePolicyDefinitionProvider;
use SymSvel\Module\Documents\Image\Settings\ImagePolicySettings;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Yaml\Yaml;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Contents\Controller\BoContentsController;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Publication\EditorialPublicImages;
use SymSvel\Module\Contents\Publication\EditorialImageDestinations;
use SymSvel\Module\Contents\Publication\EditorialImageProjectionJournal;
use SymSvel\Module\Contents\Publication\EditorialImageProjectionRecovery;
use SymSvel\Module\Documents\Recovery\ImagePublicProjectionRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Contents\Publication\EditorialImagePublication;
use SymSvel\Module\Contents\Publication\EditorialLanguageWriteParticipant;
use SymSvel\Module\Contents\Publication\EditorialSettingWriteParticipant;
use SymSvel\Module\Contents\Publication\EditorialPublicationLock;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Contents\Controller\PublicContentsController;
use SymSvel\Module\Contents\Declaration\ContentDefinition;
use SymSvel\Module\Contents\Declaration\ContentDefinitionProvider;
use SymSvel\Module\Contents\Declaration\DeclaredContentSynchronizer;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Languages\Service\LanguageCatalog;
use SymSvel\Module\Languages\Service\LanguagesSettingDefinitionProvider;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class BoContentsControllerTest extends TestCase
{
    private Connection $connection;
    private Connection $languageDb;
    private ContentRepository $repository;
    private BoContentsController $controller;
    private ContentExposure $exposure;
    private LanguageCatalog $languages;
    private array $grants = [];
    private string $actorRole = 'ROLE_DEV';
    private int $actorId = 1;
    private SettingManager $settings;
    private BoAccessGate $gate;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new ContentRepository($this->connection);
        [$languages, $this->settings, $this->languageDb] = $this->services();
        $languages->initializePrimary('fr');
        $languages->update('en', false, true);
        $gate = $this->createStub(BoAccessGate::class);
        $gate->method('check')->willReturnCallback(fn (Request $request, string $resource, string $action) =>
            $resource === 'contents' && in_array($action, $this->grants, true)
                ? new BoAccessDecision(200, $this->actorId, $this->actorRole) : new BoAccessDecision(403));
        $this->gate = $gate;
        $this->languages = $languages;
        $this->exposure = new ContentExposure($this->connection, $this->repository, new ContentCatalogue([]), $languages, new EditorialHtml());
        $this->controller = new BoContentsController($gate, $this->repository, new ContentCatalogue([]), new EditorialHtml(), $languages, $this->exposure);
    }

    protected function tearDown(): void
    {
        if (isset($this->languageDb)) $this->languageDb->close();
        if (isset($this->connection)) DatabaseFixture::close($this->connection);
    }

    public function testNativeBundlePublicationGraphCompilesAndSetupNeedsNoWorker(): void
    {
        $root=sys_get_temp_dir().'/symsvel-contents-di-'.bin2hex(random_bytes(12));
        mkdir($root,0700);
        foreach (['system','private','public'] as $directory) mkdir($root.'/'.$directory,0700);
        try {
            [, , ,$em,$doctrineRegistry,$registry]=$this->services($this->connection);
            $builder=new \Symfony\Component\DependencyInjection\ContainerBuilder();
            $configurator=(new \ReflectionClass(\Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator::class))->newInstanceWithoutConstructor();
            foreach ([new \SymSvel\Module\Settings\SettingsBundle(),new \SymSvel\Module\Languages\LanguagesBundle(),
                new \SymSvel\Module\Documents\DocumentsBundle(),new \SymSvel\Module\Contents\ContentsBundle()] as $bundle) {
                $bundle->loadExtension([],$configurator,$builder);
            }
            // Exercise the shipped writer graph without test-only bindings.
            $controllerDefinition=$builder->getDefinition(BoContentsController::class);
            self::assertSame(EditorialImagePublication::class,(string)$controllerDefinition->getArgument('$publication'));
            self::assertTrue($builder->getDefinition(EditorialLanguageWriteParticipant::class)->hasTag('symsvel.languages.write_participant'));
            self::assertTrue($builder->getDefinition(EditorialSettingWriteParticipant::class)->hasTag('symsvel.settings.write_participant'));
            $controllerDefinition->setPublic(true);

            // Real module graph with the host's fixture connection, ORM,
            // ACL and already qualified setting-provider registry. Exclude
            // unrelated controllers/commands; this is not a full Back kernel.
            $keep=[
                ContentRepository::class,EditorialHtml::class,EditorialDocuments::class,ContentCatalogue::class,ContentExposure::class,
                EditorialImageDestinations::class,EditorialImageProjectionJournal::class,EditorialPublicationLock::class,
                EditorialImagePublication::class,EditorialLanguageWriteParticipant::class,EditorialSettingWriteParticipant::class,
                BoContentsController::class,PublicContentsController::class,EditorialPublicImages::class,
                DocumentRepository::class,ImageGenerationRepository::class,ImagePublicProjectionRepository::class,
                ImagePublicProjectionService::class,DocumentService::class,LocalStorageOperator::class,StorageUrlResolver::class,
                DocumentRecovery::class,ImageGenerationService::class,ImageGenerationWriter::class,ImageWorkerClient::class,
                \SymSvel\Module\Documents\Storage\StoragePathResolver::class,\SymSvel\Module\Documents\Upload\UploadPreparer::class,
                SettingRepository::class,SettingManager::class,SettingSecretCipher::class,LanguageCatalog::class,
            ];
            foreach (array_keys($builder->getDefinitions()) as $serviceId) {
                if ($serviceId!=='service_container' && !in_array($serviceId,$keep,true)) $builder->removeDefinition($serviceId);
            }
            $hostServices=[
                Connection::class=>$this->connection,\Doctrine\ORM\EntityManagerInterface::class=>$em,
                ManagerRegistry::class=>$doctrineRegistry,SettingRegistry::class=>$registry,
                BoAccessGate::class=>$this->gate,\Psr\Log\LoggerInterface::class=>new NullLogger(),
            ];
            // ContainerBuilder::set() removes definitions. Keep synthetic
            // definitions through compilation so autowiring can resolve them.
            foreach (array_keys($hostServices) as $serviceId) {
                $builder->register($serviceId)->setSynthetic(true)->setPublic(true);
            }
            $builder->setParameter('kernel.secret','fixture-secret');
            $builder->getDefinition(LocalStorageOperator::class)->setArgument('$root',$root);
            $builder->getDefinition(EditorialPublicationLock::class)->setArgument('$storageRoot',$root);
            $builder->getDefinition(StorageUrlResolver::class)->setArgument('$publicBaseUrl','https://cdn.example.test/media')
                ->setArgument('$backendOrigin','');
            // Invalid limits would reject worker construction; setup and
            // empty eligibility edits must not resolve this lazy service.
            $builder->getDefinition(ImageWorkerClient::class)->setArguments([$root,[]]);
            foreach ([SettingManager::class,LanguageCatalog::class,PublicContentsController::class,EditorialImageProjectionJournal::class] as $serviceId) {
                $builder->getDefinition($serviceId)->setPublic(true);
            }
            $builder->compile();
            foreach ($hostServices as $serviceId=>$instance) {
                $builder->set($serviceId,$instance);
                self::assertSame($instance,$builder->get($serviceId));
            }
            $languages=$builder->get(LanguageCatalog::class);
            $settings=$builder->get(SettingManager::class);
            $languages->initializePrimary('fr');
            self::assertSame(['fr'],array_column($languages->publicLanguages(),'iso_code'));
            $languages->update('en',true,false);
            $settings->set('languages.multilingual','1');
            $settings->flush();
            self::assertSame(['en','fr'],array_column($languages->publicLanguages(),'iso_code'));
            $builder->get(EditorialImageProjectionJournal::class)->assertMaintenanceConsistent();
            self::assertInstanceOf(BoContentsController::class,$builder->get(BoContentsController::class));
            self::assertSame(404,$builder->get(PublicContentsController::class)->identity('front','fr',str_repeat('a',32))->getStatusCode());
            self::assertSame([],glob($root.'/public/*'));
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
        }
    }

    public function testAuthorizationLanguageAndSanitizedPublication(): void
    {
        $request = self::request(['kind' => 'page']);
        self::assertSame(403, $this->controller->create($request)->getStatusCode());
        $this->grants = ['edit', 'list'];
        self::assertSame(400, $this->controller->create(self::request(['kind' => 'page', 'key' => 'project.page']))->getStatusCode());
        $created = $this->controller->create($request);
        self::assertSame(201, $created->getStatusCode());
        $id = json_decode($created->getContent(), true)['data']['id'];
        self::assertSame(400, $this->controller->addLocale(self::request(['locale' => 'de', 'slug' => 'hilfe']), $id)->getStatusCode());
        self::assertSame(201, $this->controller->addLocale(self::request(['locale' => 'en', 'slug' => 'help']), $id)->getStatusCode());
        $draft = self::request(['generation' => 0, 'title' => 'Help', 'body' => '<p onclick="alert(1)">Hello <strong>world</strong></p>', 'seo_title' => '', 'seo_description' => '']);
        self::assertSame(200, $this->controller->draft($draft, $id, 'en')->getStatusCode());
        self::assertStringNotContainsString('onclick', $this->repository->revision($id, 'en', 1)['body']);
        self::assertNull($this->repository->published($id, 'en'));
        $publish = self::request(['generation' => 1, 'draft_revision' => 1]);
        self::assertSame(403, $this->controller->publish($publish, $id, 'en')->getStatusCode());
        $this->grants = ['publish'];
        self::assertSame(403, $this->controller->revision(Request::create('/'), $id, 'en', 1)->getStatusCode());
        self::assertSame(200, $this->controller->publish($publish, $id, 'en')->getStatusCode());
        self::assertSame(409, $this->controller->publish($publish, $id, 'en')->getStatusCode());
        self::assertStringContainsString('<strong>world</strong>', $this->repository->published($id, 'en')['body']);
    }

    public function testVisualPresentationSurvivesPublicationAndPublicReadForNonDeveloper(): void
    {
        $this->actorRole = 'ROLE_ADMIN';
        $this->grants = ['list', 'edit', 'publish'];
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'fr', 'styled');
        $body = '<p><span style="color: #000000"><span style="background-color: #ffff00"><span class="editorial-lead">Text</span></span></span></p>';
        $response = $this->controller->draft(self::request([
            'generation' => 0, 'title' => 'Styled', 'body' => $body,
            'seo_title' => '', 'seo_description' => '',
        ]), $id, 'fr', true);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($body, $this->repository->published($id, 'fr')['body']);
        $this->exposure->change($id, 'front', 'public', 0);
        self::assertSame($body, $this->exposure->bySlug('front', 'fr', 'styled')['body']);
    }

    public function testDirectPublicationRequiresBothPermissionsAndSanitizesPageAndFaq(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'direct');
        $payload = ['generation' => 0, 'title' => 'Help', 'body' => '<p onclick="alert(1)">Hello</p>', 'seo_title' => '', 'seo_description' => ''];
        foreach ([['edit'], ['publish']] as $grants) {
            $this->grants = $grants;
            self::assertSame(403, $this->controller->draft(self::request($payload), $id, 'en', true)->getStatusCode());
            self::assertSame(0, $this->repository->state($id, 'en')['generation']);
        }
        $this->grants = ['edit', 'publish'];
        $response = $this->controller->draft(self::request($payload), $id, 'en', true);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['generation' => 2, 'draft_revision' => null, 'published_revision' => 1], json_decode($response->getContent(), true)['data']);
        self::assertStringNotContainsString('onclick', $this->repository->published($id, 'en')['body']);
        self::assertSame(409, $this->controller->draft(self::request($payload), $id, 'en', true)->getStatusCode());
        $faq = $this->repository->create('faq');
        $this->repository->addLocale($faq, 'en', 'direct-faq');
        $response = $this->controller->faqDraft(self::request(['generation' => 0, 'title' => 'FAQ', 'items' => [['question' => 'Question?', 'answer' => 'Answer']], 'seo_title' => '', 'seo_description' => '']), $faq, 'en', true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Answer', $this->repository->published($faq, 'en')['body']);
    }

    public function testPublicationDeadlockReturnsConflictWithoutAutomaticRetry(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['kind'=>'legal', 'body'=>'<p>Text</p>']);
        $deadlock = new \Doctrine\DBAL\Exception\DeadlockException(
            \Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('Fixture deadlock')), null,
        );
        $connection->expects(self::exactly(2))->method('transactional')->willThrowException($deadlock);
        $repository = new ContentRepository($connection);
        $controller = new BoContentsController($this->gate, $repository, new ContentCatalogue([]), new EditorialHtml(), $this->languages, $this->exposure);
        $this->grants = ['edit', 'publish'];
        $id = str_repeat('a', 32);
        $responses = [
            $controller->publish(self::request(['generation'=>3, 'draft_revision'=>3]), $id, 'fr'),
            $controller->draft(self::request(['generation'=>2, 'title'=>'Text', 'body'=>'<p>Text</p>', 'seo_title'=>'', 'seo_description'=>'']), $id, 'fr', true),
        ];
        foreach ($responses as $response) {
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['error'=>['code'=>'conflict']], json_decode($response->getContent(), true));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function testRevisionModeRequiresBothPermissionsAndExplicitCurrentConfirmation(): void
    {
        $id = $this->repository->create('legal');
        $this->repository->addLocale($id, 'en', 'terms-versioned');
        $enable = ['revision' => true, 'revision_generation' => 0];
        foreach ([['edit'], ['publish']] as $grants) {
            $this->grants = $grants;
            self::assertSame(403, $this->controller->revisionMode(self::request($enable), $id)->getStatusCode());
        }
        $this->grants = ['edit', 'publish', 'list'];
        self::assertSame(200, $this->controller->revisionMode(self::request($enable), $id)->getStatusCode());
        $this->repository->saveAndPublish($id, 'en', 0, 'Terms', 'Text');
        $detail = json_decode($this->controller->detail(Request::create('/'), $id)->getContent(), true)['data'];
        self::assertTrue($detail['revision']);
        self::assertSame(1, $detail['locales'][0]['official_version']);
        self::assertTrue($detail['locales'][0]['has_official_versions']);
        $disable = ['revision' => false, 'revision_generation' => $detail['revision_generation']];
        self::assertSame(409, $this->controller->revisionMode(self::request($disable), $id)->getStatusCode());
        self::assertSame(400, $this->controller->revisionMode(self::request($disable + ['confirm_disable' => 'true']), $id)->getStatusCode());
        self::assertSame(200, $this->controller->revisionMode(self::request($disable + ['confirm_disable' => true]), $id)->getStatusCode());
        $this->repository->saveAndPublish($id, 'en', 2, 'Ordinary', 'Unversioned text');
        $detail = json_decode($this->controller->detail(Request::create('/'), $id)->getContent(), true)['data'];
        self::assertFalse($detail['revision']);
        self::assertNull($detail['locales'][0]['official_version']);
        self::assertTrue($detail['locales'][0]['has_official_versions']);
        $this->repository->addLocale($id, 'fr', 'terms-unversioned-fr');
        $detail = json_decode($this->controller->detail(Request::create('/'), $id)->getContent(), true)['data'];
        self::assertFalse($detail['locales'][1]['has_official_versions']);
        $versions = $this->controller->officialVersions(Request::create('/'), $id, 'en');
        self::assertSame(200, $versions->getStatusCode());
        self::assertSame([1], array_column(json_decode($versions->getContent(), true)['data'], 'version_number'));
        $this->grants = [];
        self::assertSame(403, $this->controller->officialVersions(Request::create('/'), $id, 'en')->getStatusCode());
    }

    public function testSlugPreviewUsesTheNativeGeneratorWithoutReservingAnIdentity(): void
    {
        $request=Request::create('/','GET',['locale'=>'fr','title'=>'Été à Paris']);
        self::assertSame(403,$this->controller->slugPreview($request)->getStatusCode());
        $this->grants=['edit','list'];
        $preview=$this->controller->slugPreview($request);
        self::assertSame(200,$preview->getStatusCode());
        self::assertSame('ete-a-paris',json_decode($preview->getContent(),true)['data']['slug']);
        self::assertTrue($preview->headers->hasCacheControlDirective('no-store'));
        self::assertSame([], $this->repository->list());
        self::assertSame(0,$this->repository->structureGeneration());
        self::assertSame(400,$this->controller->slugPreview(Request::create('/','GET',['locale'=>'zzzz','title'=>'Title']))->getStatusCode());
        self::assertSame(400,$this->controller->slugPreview(Request::create('/','GET',['locale'=>'fr','title'=>' ']))->getStatusCode());
        $body=['kind'=>'section','locale'=>'fr','title'=>'Été à Paris','body'=>'','seo_title'=>'Été à Paris','seo_description'=>''];
        $first=json_decode($this->controller->initialDraft(self::request($body))->getContent(),true)['data'];
        $second=json_decode($this->controller->initialDraft(self::request($body))->getContent(),true)['data'];
        self::assertSame('ete-a-paris',$first['slug']);
        self::assertNotSame($first['slug'],$second['slug']);
        self::assertSame('ete-a-paris',json_decode($this->controller->slugPreview($request)->getContent(),true)['data']['slug']);
        self::assertSame('Été à Paris',$this->repository->revision($first['id'],'fr',1)['seo_title']);
    }

    public function testInitialDraftUsesConfiguredPrimaryAndReservesUniqueStableSlugs(): void
    {
        $body=['kind'=>'section','locale'=>'fr','title'=>'Été à Paris','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>''];
        self::assertSame(403,$this->controller->initialDraft(self::request($body))->getStatusCode());
        $this->grants=['edit','list'];
        self::assertSame(409,$this->controller->initialDraft(self::request(array_replace($body,['locale'=>'en'])))->getStatusCode());
        self::assertSame(400,$this->controller->initialDraft(self::request(array_replace($body,['title'=>''])))->getStatusCode());
        self::assertSame([],$this->repository->list());
        self::assertSame(0,$this->repository->structureGeneration());
        $first=$this->controller->initialDraft(self::request($body));
        self::assertSame(201,$first->getStatusCode());
        $first=json_decode($first->getContent(),true)['data'];
        $id=$first['id'];
        self::assertSame('fr',$first['locale']);
        self::assertSame('ete-a-paris',$first['slug']);
        self::assertSame(1,$first['draft_revision']);
        self::assertNull($this->repository->published($id,'fr'));
        $second=$this->controller->initialDraft(self::request($body));
        self::assertSame(201,$second->getStatusCode());
        $second=json_decode($second->getContent(),true)['data'];
        self::assertSame('ete-a-paris-'.substr($second['id'],0,8),$second['slug']);
        self::assertNotSame($first['slug'],$second['slug']);
        $translation=['title'=>'Summer in Paris','body'=>'<p>English</p>','seo_title'=>'','seo_description'=>''];
        self::assertSame(201,$this->controller->translationDraft(self::request($translation),$id,'en')->getStatusCode());
        self::assertSame(409,$this->controller->translationDraft(self::request($translation),$id,'en')->getStatusCode());
        self::assertSame('summer-in-paris',array_column($this->repository->locales($id),'slug','locale')['en']);
        self::assertSame(200,$this->controller->draft(self::request(['generation'=>1,'title'=>'Changed title','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>'']),$id,'fr')->getStatusCode());
        self::assertSame('ete-a-paris',array_column($this->repository->locales($id),'slug','locale')['fr']);
        self::assertSame(400,$this->controller->initialDraft(self::request(array_replace($body,['kind'=>'page','parent_id'=>str_repeat('f',32)])))->getStatusCode());
        self::assertCount(2,$this->repository->list());
    }

    public function testInitialPublicationAndVersionedCreationAreAtomicAndRequireBothPermissions(): void
    {
        $body=['kind'=>'legal','locale'=>'fr','title'=>'Conditions','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>''];
        $this->grants=['edit'];
        self::assertSame(403,$this->controller->initialDraft(self::request($body),true)->getStatusCode());
        self::assertSame(403,$this->controller->initialDraft(self::request($body+['revision'=>true]))->getStatusCode());
        self::assertSame(400,$this->controller->initialDraft(self::request($body+['revision'=>'true']))->getStatusCode());
        self::assertSame([],$this->repository->list());
        $this->grants=['edit','publish','list'];
        self::assertSame(409,$this->controller->initialDraft(self::request(array_replace($body,['locale'=>'en'])),true)->getStatusCode());
        self::assertSame(400,$this->controller->initialDraft(self::request(array_replace($body,['title'=>'','revision'=>true])),true)->getStatusCode());
        self::assertSame([],$this->repository->list());
        self::assertSame(0,$this->repository->structureGeneration());

        $created=$this->controller->initialDraft(self::request($body+['revision'=>true]),true);
        self::assertSame(201,$created->getStatusCode());
        $data=json_decode($created->getContent(),true)['data'];
        $id=$data['id'];
        self::assertSame(2,$data['generation']);
        self::assertNull($data['draft_revision']);
        self::assertSame(1,$data['published_revision']);
        self::assertTrue($this->repository->revisionMode($id)['revision']);
        self::assertSame([1],array_column($this->repository->officialVersions($id,'fr'),'version_number'));

        $translation=['title'=>'Terms','body'=>'<p>English</p>','seo_title'=>'','seo_description'=>''];
        $this->grants=['edit'];
        self::assertSame(403,$this->controller->translationDraft(self::request($translation),$id,'en',true)->getStatusCode());
        self::assertCount(1,$this->repository->locales($id));
        $this->grants=['edit','publish'];
        self::assertSame(400,$this->controller->translationDraft(self::request($translation+['revision'=>false]),$id,'en',true)->getStatusCode());
        self::assertSame(201,$this->controller->translationDraft(self::request($translation),$id,'en',true)->getStatusCode());
        self::assertSame(409,$this->controller->translationDraft(self::request($translation),$id,'en',true)->getStatusCode());
        self::assertSame([1],array_column($this->repository->officialVersions($id,'en'),'version_number'));

        $draft=$this->controller->initialDraft(self::request($body+['revision'=>true]));
        self::assertSame(201,$draft->getStatusCode());
        $draftId=json_decode($draft->getContent(),true)['data']['id'];
        self::assertTrue($this->repository->revisionMode($draftId)['revision']);
        self::assertNull($this->repository->published($draftId,'fr'));
        self::assertSame([],$this->repository->officialVersions($draftId,'fr'));
    }

    public function testEditorialStructureApiUsesNativePermissionsAndPreservesLegacyList(): void
    {
        $root = $this->repository->create('section');
        $request = self::request(['kind'=>'page','parent_id'=>$root]);
        self::assertSame(403,$this->controller->create($request)->getStatusCode());
        $this->grants = ['edit'];
        $id = json_decode($this->controller->create($request)->getContent(),true)['data']['id'];
        self::assertSame(403,$this->controller->structure(Request::create('/?kind=page&parent_id='.$root))->getStatusCode());
        $this->grants = ['list'];
        $data = json_decode($this->controller->structure(Request::create('/?kind=page&parent_id='.$root))->getContent(),true)['data'];
        self::assertSame([$id],array_column($data['items'],'id'));
        self::assertSame(2,$data['generation']);
        $move = self::request(['generation'=>2,'parent_id'=>null,'before'=>null]);
        self::assertSame(403,$this->controller->move($move,$id)->getStatusCode());
        $detail = json_decode($this->controller->detail(Request::create('/'),$id)->getContent(),true)['data'];
        self::assertSame($root,$detail['parent_id']);
        self::assertSame([$root],array_column($detail['breadcrumbs'],'id'));
        $this->grants = ['edit','list'];
        self::assertSame(200,$this->controller->move($move,$id)->getStatusCode());
        self::assertSame(409,$this->controller->move($move,$id)->getStatusCode());
        self::assertSame(400,$this->controller->move(self::request(['generation'=>3,'parent_id'=>$id,'before'=>null]),$id)->getStatusCode());
        $list = json_decode($this->controller->index(Request::create('/'))->getContent(),true)['data'];
        self::assertContains($id,array_column($list,'id'));
        self::assertArrayNotHasKey('parent_id',$list[0]);
    }

    public function testExplicitExposureExactLanguageAndRevocation(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'fr', 'aide');
        $this->repository->addLocale($id, 'en', 'help');
        $this->repository->saveDraft($id, 'fr', 0, 'Aide', '<p>Version publique</p>');
        $this->repository->publish($id, 'fr', 1, 1);
        $this->repository->saveDraft($id, 'fr', 2, 'Secret', '<p>Brouillon</p>');
        $this->repository->saveDraft($id, 'en', 0, 'Help', '<p>English</p>');
        $this->repository->publish($id, 'en', 1, 1);
        $public = new PublicContentsController($this->exposure);
        self::assertSame(404, $public->page('front', 'fr', 'aide')->getStatusCode());
        $this->grants = ['edit'];
        $request = self::request(['visibility' => 'public', 'generation' => 0]);
        self::assertSame(403, $this->controller->exposure($request, $id, 'front')->getStatusCode());
        $this->grants = ['publish'];
        self::assertSame(200, $this->controller->exposure($request, $id, 'front')->getStatusCode());
        self::assertSame(409, $this->controller->exposure($request, $id, 'front')->getStatusCode());
        $response = $public->page('front', 'fr', 'aide');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('Aide', json_decode($response->getContent(), true)['data']['title']);
        self::assertSame([$id => ['title' => 'Aide', 'slug' => 'aide']], $this->exposure->publicLinks('front', 'fr', [$id, str_repeat('f', 32)]));
        self::assertSame([], $this->exposure->publicLinks('front', 'en', [$id]));
        self::assertSame([], $this->exposure->publicLinks('app', 'fr', [$id]));
        self::assertStringNotContainsString('Brouillon', $response->getContent());
        self::assertSame(404, $public->identity('app', 'fr', $id)->getStatusCode());
        self::assertSame(404, $public->identity('front', 'en', $id)->getStatusCode());
        self::assertSame(404, $public->page('front', 'fr', 'help')->getStatusCode());
        self::assertSame(200, $this->controller->exposure(self::request(['visibility' => 'hidden', 'generation' => 1]), $id, 'front')->getStatusCode());
        self::assertSame(404, $public->identity('front', 'fr', $id)->getStatusCode());
        self::assertNotNull($this->repository->published($id, 'fr'));
        self::assertSame([], $this->exposure->publicLinks('front', 'fr', [$id]));
    }

    public function testPublicHierarchyUsesOnlyExactPublishedLinksAndKeepsIndependentExposure(): void
    {
        $r = $this->repository;
        $root = $r->create('section');
        $sub = $r->create('section',null,$root);
        $first = $r->create('page',null,$root);
        $second = $r->create('page',null,$root);
        $draft = $r->create('page',null,$root);
        $hidden = $r->create('page',null,$root);
        $wrongScope = $r->create('page',null,$root);
        $wrongLocale = $r->create('page',null,$root);
        foreach ([$root=>'Root',$sub=>'Sub',$first=>'First',$second=>'Second',$draft=>'Draft secret',$hidden=>'Hidden secret',$wrongScope=>'App only'] as $id=>$title) {
            $r->addLocale($id,'fr','page-'.$id);
            $r->saveDraft($id,'fr',0,$title,'<p>Text</p>');
            if ($id !== $draft) $r->publish($id,'fr',1,1);
            if ($id !== $hidden) $this->exposure->change($id,$id === $wrongScope ? 'app' : 'front','public',0);
        }
        $r->addLocale($wrongLocale,'en','other-language');
        $r->saveDraft($wrongLocale,'en',0,'English secret','<p>Text</p>');
        $r->publish($wrongLocale,'en',1,1);
        $this->exposure->change($wrongLocale,'front','public',0);
        $r->saveDraft($first,'fr',2,'Unpublished title','<p>New draft</p>');
        $r->move($second,$root,$first,$r->structureGeneration());
        $controller = new PublicContentsController($this->exposure);
        $response = $controller->page('front','fr','page-'.$root);
        self::assertSame(200,$response->getStatusCode());
        $nav = json_decode($response->getContent(),true)['data']['navigation'];
        self::assertNull($nav['parent']);
        self::assertSame([$sub],array_column($nav['sections']['items'],'id'));
        self::assertSame([$second,$first],array_column($nav['articles']['items'],'id'));
        self::assertSame(['Second','First'],array_column($nav['articles']['items'],'title'));
        self::assertNull($nav['articles']['next']);
        foreach ([$draft,$hidden,$wrongScope,$wrongLocale] as $secret) self::assertStringNotContainsString($secret,$response->getContent());
        $child = $controller->page('front','fr','page-'.$first);
        self::assertSame($root,json_decode($child->getContent(),true)['data']['navigation']['parent']['id']);
        self::assertSame(404,$controller->children(Request::create('/'),'app','fr',$root,'page')->getStatusCode());
        self::assertSame(404,$controller->children(Request::create('/'),'front','fr',$first,'page')->getStatusCode());
        self::assertSame(400,$controller->children(Request::create('/?offset=-1'),'front','fr',$root,'page')->getStatusCode());
        $this->exposure->change($root,'front','hidden',1);
        self::assertSame(404,$controller->children(Request::create('/'),'front','fr',$root,'page')->getStatusCode());
        $child = $controller->page('front','fr','page-'.$first);
        self::assertSame(200,$child->getStatusCode());
        self::assertNull(json_decode($child->getContent(),true)['data']['navigation']['parent']);
        self::assertSame([$first=>['title'=>'First','slug'=>'page-'.$first]],$this->exposure->publicLinks('front','fr',[$first]));
    }

    public function testAttachedArticleMenuEligibilityDoesNotChangeExposure(): void
    {
        $r=$this->repository;
        $section=$r->create('section');
        $article=$r->create('page');
        $r->addLocale($article,'fr','menu-article');
        $r->saveDraft($article,'fr',0,'Article','<p>Text</p>');
        $r->publish($article,'fr',1,1);
        $this->exposure->change($article,'front','public',0);
        self::assertSame(['app'=>true,'front'=>true],$this->exposure->menuScopes($article));
        $r->move($article,$section,null,$r->structureGeneration());
        self::assertSame(['app'=>false,'front'=>false],$this->exposure->menuScopes($article));
        self::assertTrue($this->exposure->settings($article)['front']['eligible']);
        self::assertSame('Article',$this->exposure->byId('front','fr',$article)['title']);
        self::assertSame([$article=>['title'=>'Article','slug'=>'menu-article']],$this->exposure->publicLinks('front','fr',[$article]));
        self::assertSame(['app'=>true,'front'=>true],$this->exposure->menuScopes($section));
        $r->move($article,null,null,$r->structureGeneration());
        self::assertSame(['app'=>true,'front'=>true],$this->exposure->menuScopes($article));
    }

    public function testSectionDeletionRevokesPublishedLinksAndRequiresBothCapabilities(): void
    {
        $r=$this->repository;
        $root=$r->create('section');
        $child=$r->create('page',null,$root);
        foreach ([$root,$child] as $id) {
            $r->addLocale($id,'fr','page-'.$id);
            $r->saveDraft($id,'fr',0,'Title','<p>Text</p>');
            $r->publish($id,'fr',1,1);
            $this->exposure->change($id,'front','public',0);
        }
        $this->grants=['list','edit'];
        self::assertSame(['section'=>0,'page'=>1],json_decode($this->controller->detail(Request::create('/'),$root)->getContent(),true)['data']['child_counts']);
        $plan=json_decode($this->controller->deletionPlan(Request::create('/'),$root)->getContent(),true)['data'];
        self::assertSame(1,$plan['articles']);
        $request=self::request(['strategy'=>'trash','target'=>null,'generation'=>$plan['generation']]);
        self::assertSame(403,$this->controller->delete($request,$root)->getStatusCode());
        $this->grants=['list','edit','publish'];
        self::assertSame(200,$this->controller->delete($request,$root)->getStatusCode());
        self::assertSame([], $this->exposure->publicLinks('front','fr',[$root,$child]));
        self::assertNull($this->exposure->byId('front','fr',$child));
        self::assertSame(404,$this->controller->detail(Request::create('/'),$root)->getStatusCode());
        self::assertSame(404,$this->controller->revision(Request::create('/'),$child,'fr',1)->getStatusCode());
        self::assertSame(['app'=>false,'front'=>false],$this->exposure->menuScopes($child));
        $trash=json_decode($this->controller->trash(Request::create('/'))->getContent(),true)['data'];
        self::assertCount(2,$trash['items']);
        self::assertSame(200,$this->controller->restoreTrash(self::request(['generation'=>$trash['generation']]),$root)->getStatusCode());
        self::assertSame(['app'=>false,'front'=>false],array_map(static fn(array $scope):bool=>$scope['visibility']==='public',$this->exposure->settings($child)));
        self::assertSame([], $this->exposure->publicLinks('front','fr',[$root,$child]));
        self::assertSame($root,$r->structureEntry($child)['parent_id']);
    }

    public function testPublicChildPaginationIsBoundedAndOrdered(): void
    {
        $r=$this->repository;
        $root=$r->create('section');
        $r->addLocale($root,'fr','root-pagination');
        $r->saveDraft($root,'fr',0,'Root','');
        $r->publish($root,'fr',1,1);
        $this->exposure->change($root,'front','public',0);
        $ids=[];
        for ($i=0;$i<52;$i++) {
            $id=$r->create('page',null,$root);
            $r->addLocale($id,'fr','child-'.$i);
            $r->saveDraft($id,'fr',0,'Child '.$i,'');
            $r->publish($id,'fr',1,1);
            $this->exposure->change($id,'front','public',0);
            $ids[]=$id;
        }
        $controller=new PublicContentsController($this->exposure);
        $first=json_decode($controller->children(Request::create('/'),'front','fr',$root,'page')->getContent(),true)['data'];
        $second=json_decode($controller->children(Request::create('/?offset=50'),'front','fr',$root,'page')->getContent(),true)['data'];
        self::assertSame(array_slice($ids,0,50),array_column($first['items'],'id'));
        self::assertSame(50,$first['next']);
        self::assertSame(array_slice($ids,50),array_column($second['items'],'id'));
        self::assertNull($second['next']);
    }

    public function testDeclaredScopeAndProviderRemovalFailClosed(): void
    {
        $id = $this->repository->create('legal', 'project.terms');
        $this->repository->addLocale($id, 'fr', 'cgu');
        $this->repository->saveDraft($id, 'fr', 0, 'CGU', '<p>Texte</p>');
        $this->repository->publish($id, 'fr', 1, 1);
        $provider = new class implements ContentDefinitionProvider {
            public function definitions(): iterable
            {
                yield new ContentDefinition('project.terms', 'legal', ['front'], 'bo.project.terms');
            }
        };
        $exposure = new ContentExposure($this->connection, $this->repository, new ContentCatalogue([$provider]), $this->languages, new EditorialHtml());
        self::assertSame(1, $exposure->change($id, 'front', 'public', 0));
        self::assertNotNull($exposure->byId('front', 'fr', $id));
        self::assertNull($this->exposure->byId('front', 'fr', $id));
        self::assertNull($exposure->byId('app', 'fr', $id));
        $this->expectException(\DomainException::class);
        $exposure->change($id, 'app', 'public', 0);
    }

    public function testHistoryAndRestoreKeepPublishedRevisionAndRespectPermissions(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'fr', 'history');
        $this->repository->addLocale($id, 'en', 'history');
        $this->repository->setRevisionMode($id,true,0);
        $this->repository->saveAndPublish($id, 'fr', 0, 'First', '<p onclick="alert(1)">Old</p>', 'SEO', 'Description');
        $this->repository->saveAndPublish($id, 'fr', 2, 'Second', '<p>Live</p>');
        $this->repository->saveDraft($id, 'en', 0, 'English', 'Different');
        $restore = self::request(['generation' => 4, 'revision' => 1]);
        self::assertSame(403, $this->controller->history(Request::create('/'), $id, 'fr')->getStatusCode());
        $this->grants = ['list'];
        $history = $this->controller->history(Request::create('/'), $id, 'fr');
        self::assertSame([3,1], array_column(json_decode($history->getContent(),true)['data'],'revision'));
        self::assertStringNotContainsString('onclick', $history->getContent());
        self::assertSame([1], array_column(json_decode($this->controller->history(Request::create('/?before=3'),$id,'fr')->getContent(),true)['data'],'revision'));
        self::assertSame(400,$this->controller->history(Request::create('/?before=-1'),$id,'fr')->getStatusCode());
        self::assertSame(403,$this->controller->restore($restore,$id,'fr')->getStatusCode());
        $this->grants = ['edit'];
        self::assertSame(404,$this->controller->restore(self::request(['generation'=>4,'revision'=>99]),$id,'fr')->getStatusCode());
        self::assertSame(200,$this->controller->restore($restore,$id,'fr')->getStatusCode());
        self::assertSame(409,$this->controller->restore($restore,$id,'fr')->getStatusCode());
        self::assertSame('Second',$this->repository->published($id,'fr')['title']);
        self::assertSame('First',$this->repository->revision($id,'fr',5)['title']);
        self::assertSame('SEO',$this->repository->revision($id,'fr',5)['seo_title']);
        self::assertStringNotContainsString('onclick',$this->repository->revision($id,'fr',5)['body']);
        self::assertStringContainsString('onclick',$this->repository->revision($id,'fr',1)['body']);
        self::assertSame(1,$this->repository->state($id,'en')['generation']);
        self::assertSame([5,3,1],array_column($this->repository->history($id,'fr'),'revision'));
    }

    public function testStructuredFaqSharesPublicationAndHistoryWithoutRawHtml(): void
    {
        $id = $this->repository->create('faq');
        $this->repository->addLocale($id, 'fr', 'faq');
        $this->grants = ['edit', 'list', 'publish'];
        $first = [['question'=>'Question <script>', 'answer'=>"Réponse\n<img src=x>"]];
        $payload = ['generation'=>0, 'title'=>'FAQ', 'items'=>$first, 'seo_title'=>'', 'seo_description'=>''];
        self::assertSame(400, $this->controller->faqDraft(self::request(array_replace($payload,['items'=>[]])), $id, 'fr')->getStatusCode());
        self::assertSame(200, $this->controller->faqDraft(self::request($payload), $id, 'fr')->getStatusCode());
        self::assertSame(400, $this->controller->draft(self::request(['generation'=>1,'title'=>'FAQ','body'=>'Raw','seo_title'=>'','seo_description'=>'']),$id,'fr')->getStatusCode());
        $revision = json_decode($this->controller->revision(Request::create('/'),$id,'fr',1)->getContent(),true)['data'];
        self::assertSame($first,$revision['faq_items']);
        self::assertStringNotContainsString('<script>', $revision['body']);
        self::assertStringNotContainsString('<img', $revision['body']);
        self::assertSame(200,$this->controller->publish(self::request(['generation'=>1,'draft_revision'=>1]),$id,'fr')->getStatusCode());
        $this->exposure->change($id,'front','public',0);
        $second = [['question'=>'Second','answer'=>'Draft']];
        self::assertSame(200,$this->controller->faqDraft(self::request(array_replace($payload,['generation'=>2,'items'=>$second])),$id,'fr')->getStatusCode());
        self::assertSame($first,$this->exposure->byId('front','fr',$id)['faq_items']);
        self::assertSame(409,$this->controller->faqDraft(self::request(array_replace($payload,['generation'=>2,'items'=>$second])),$id,'fr')->getStatusCode());
        self::assertSame(200,$this->controller->restore(self::request(['generation'=>3,'revision'=>1]),$id,'fr')->getStatusCode());
        self::assertSame($first,json_decode($this->controller->revision(Request::create('/'),$id,'fr',4)->getContent(),true)['data']['faq_items']);
        self::assertSame(1,$this->exposure->byId('front','fr',$id)['revision']);
        $page = $this->repository->create('page');
        $this->repository->addLocale($page,'fr','page');
        self::assertSame(400,$this->controller->faqDraft(self::request($payload),$page,'fr')->getStatusCode());
    }

    public function testImageHttpImportConfirmationCancellationAndExistingUsage(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('imagepng') || !function_exists('pcntl_alarm')
            || !function_exists('posix_setrlimit') || !function_exists('proc_open')) {
            if (getenv('SYMSVEL_CONTENTS_QUALIFY_IMAGES') === '1') self::fail('Image qualification prerequisites missing.');
            self::markTestSkipped('Linux GD worker qualification prerequisites missing.');
        }
        $root = sys_get_temp_dir().'/symsvel-contents-image-http-'.bin2hex(random_bytes(12));
        mkdir($root,0700);
        foreach (['system','private','public'] as $directory) mkdir($root.'/'.$directory,0700);
        try {
            // Qualify all runtime eligibility writes on the SAME connection
            // as Contents, not on the isolated language fixture used by
            // other controller tests. Resolve the coordinator lazily.
            $publication=null;
            $sharedSettings=null;
            $resolvePublication=static function () use (&$publication): EditorialImagePublication {
                return $publication ?? throw new \LogicException('Publication unavailable');
            };
            $resolveSettings=static function () use (&$sharedSettings): SettingManager {
                return $sharedSettings ?? throw new \LogicException('Settings unavailable');
            };
            $languageParticipant=new EditorialLanguageWriteParticipant($this->connection,$resolvePublication);
            $settingParticipant=new EditorialSettingWriteParticipant($this->connection,$resolvePublication,$resolveSettings);
            [$this->languages,$sharedSettings]=$this->services($this->connection,[$languageParticipant],[$settingParticipant]);
            $this->settings=$sharedSettings;
            $this->languages->initializePrimary('fr');
            $this->exposure=new ContentExposure($this->connection,$this->repository,new ContentCatalogue([]),$this->languages,new EditorialHtml());
            $storage = new LocalStorageOperator($root);
            $repository = new DocumentRepository($this->connection);
            $service = new DocumentService($repository,$storage,new StorageUrlResolver('https://cdn.example.test'));
            $editorial = new EditorialDocuments($this->connection,$this->repository,$service,new DocumentRecovery($repository,$storage));
            $generations = new ImageGenerationRepository($this->connection);
            $confirmations = new EditorialImageConfirmations($this->connection,$this->repository,$editorial);
            $resolved = 0;
            $factory = function () use (&$resolved,$root,$storage,$repository,$generations): ImageGenerationService {
                ++$resolved;
                return new ImageGenerationService($repository,$storage,new ImageWorkerClient($root,
                    new ImageDecodeBudget(4_000_000,128*1024*1024),
                    new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY),
                    new ImageGenerationWriter($repository,$generations,$storage));
            };
            $destinations = new EditorialImageDestinations($this->exposure,$this->repository,$editorial,$generations);
            $native = new ImagePublicProjectionRepository($this->connection);
            $journal = new EditorialImageProjectionJournal($this->connection,$destinations,$generations,$native,$repository);
            $publisher = new ImagePublicProjectionService($repository,$generations,$native,$storage);
            // No lock volume during controller construction or list requests.
            $offline = new EditorialPublicationLock($root.'/missing-volume');
            $entered = false;
            try {
                $offline->run(static function () use (&$entered): void { $entered = true; });
                self::fail('Unavailable volume accepted a writer.');
            } catch (\SymSvel\Module\Contents\Publication\PublicationLockUnavailable) {
                self::assertFalse($entered);
                self::assertDirectoryDoesNotExist($root.'/missing-volume');
            }
            $lock = new EditorialPublicationLock($root);
            $recovery = new EditorialImageProjectionRecovery($this->connection,$lock,$journal,
                new ImagePublicProjectionRecovery($repository,$native,new DocumentRecovery($repository,$storage)),$repository,$publisher);
            $publication = new EditorialImagePublication($this->connection,$lock,$journal,$generations,$publisher,$factory);
            $this->languages->update('en',false,true);
            $imports = new EditorialImageImports($editorial,$confirmations,$generations,new ImagePolicySettings($this->settings),$factory);
            $translator = new Translator('en');
            $translator->addLoader('array',new ArrayLoader());
            $translationDir = dirname((new \ReflectionClass(DocumentService::class))->getFileName()).'/translations';
            foreach (['fr','en'] as $language) $translator->addResource('array',Yaml::parseFile($translationDir.'/documents.'.$language.'.yaml'),$language,'documents');
            $api = new ContentsImagesController($this->gate,$imports,$this->languages,new DocumentErrorTranslator($translator),new NullLogger());
            $id = $this->repository->create('page');
            $this->repository->addLocale($id,'fr','images');
            $this->repository->addLocale($id,'en','images-en');
            $other = $this->repository->create('page');
            $this->repository->addLocale($other,'fr','other-images');
            $path = $root.'/source.png';
            $image = imagecreatetruecolor(3840,960);
            imagepng($image,$path);
            unset($image);
            $file = static fn () => Request::create('/','POST',[],[],['file'=>new UploadedFile($path,'source.png','image/png',UPLOAD_ERR_OK,true)]);
            $body = static fn (JsonResponse $response) => json_decode($response->getContent(),true,8,JSON_THROW_ON_ERROR);
            self::assertSame(403,$api->upload($file(),$id,'fr','gallery')->getStatusCode());
            self::assertSame(0,$resolved);
            $this->grants = ['edit','list'];
            self::assertSame(400,$api->upload($file(),$id,'de','gallery')->getStatusCode());
            self::assertSame(0,$resolved);
            $warningResponse = $api->upload($file(),$id,'fr','gallery');
            self::assertSame(202,$warningResponse->getStatusCode());
            self::assertTrue($warningResponse->headers->hasCacheControlDirective('no-store'));
            $warning = $body($warningResponse)['data'];
            self::assertSame(['status','uploadId','usage','confirmationId','expiresAt','width','height','insufficient'],array_keys($warning));
            self::assertSame(['modal'],$warning['insufficient']);
            $upload = $warning['uploadId'];
            $intent = $warning['confirmationId'];
            self::assertNull($editorial->ownedDocument($id,'fr',$upload));
            self::assertSame([],$editorial->available($id,'fr'));
            self::assertSame(400,$api->confirm(self::request(['confirmed'=>'true']),$id,'fr',$upload,'gallery',$intent)->getStatusCode());
            $this->grants = ['list'];
            self::assertSame(403,$api->confirm(self::request(['confirmed'=>true]),$id,'fr',$upload,'gallery',$intent)->getStatusCode());
            $this->grants = ['edit','list'];
            $this->actorId = 2;
            self::assertSame(409,$api->confirm(self::request(['confirmed'=>true]),$id,'fr',$upload,'gallery',$intent)->getStatusCode());
            $this->actorId = 1;
            foreach ([[$other,'fr','gallery'],[$id,'en','gallery'],[$id,'fr','cover']] as [$owner,$locale,$usage]) {
                self::assertSame(409,$api->confirm(self::request(['confirmed'=>true]),$owner,$locale,$upload,$usage,$intent)->getStatusCode());
            }
            $ready = $api->confirm(self::request(['confirmed'=>true]),$id,'fr',$upload,'gallery',$intent);
            self::assertSame(200,$ready->getStatusCode());
            self::assertSame($upload,$body($ready)['data']['document']['id']);
            self::assertNotNull($editorial->ownedDocument($id,'fr',$upload));
            self::assertSame(409,$api->confirm(self::request(['confirmed'=>true]),$id,'fr',$upload,'gallery',$intent)->getStatusCode());
            self::assertSame(200,$api->prepare(Request::create('/','POST'),$id,'fr',$upload,'cover')->getStatusCode());
            $before = $resolved;
            self::assertSame(200,$api->prepare(Request::create('/','POST'),$id,'fr',$upload,'cover')->getStatusCode());
            self::assertSame($before,$resolved);

            // Planning uses the exact published revision, not the current
            // draft or whichever generation happens to be bound now.
            $this->repository->saveDraft($id,'fr',0,'Images','<p>Text</p>',attachments:[$upload]);
            $this->exposure->change($id,'front','public',0);
            self::assertSame([],$destinations->desired('front','fr',$id));
            $this->repository->publish($id,'fr',1,1);
            $gallery = $destinations->desired('front','fr',$id);
            $refuseMaintenance=static function () use ($journal): void {
                try {
                    $journal->assertMaintenanceConsistent();
                    self::fail('Inconsistent projection metadata must prevent maintenance completion.');
                } catch (\DomainException $error) {
                    self::assertSame('contents.documents.recovery_conflict',$error->getMessage());
                }
            };
            // Missing all attempts is not equivalent to a consistent empty journal.
            $refuseMaintenance();
            self::assertSame([[
                'scope'=>'front','contentId'=>$id,'locale'=>'fr','revision'=>1,
                'uploadId'=>$upload,'usage'=>'gallery','generationId'=>$intent,
                'slots'=>['thumbnail'=>'thumbnail','list'=>'list','cover'=>'cover','modal'=>'modal'],
            ]],$gallery);
            self::assertSame([],$destinations->desired('app','fr',$id));
            self::assertSame([],$destinations->desired('front','en',$id));
            self::assertSame([],$destinations->desired('front','fr',$other));
            $this->exposure->change($id,'app','public',0);
            self::assertSame([array_replace($gallery[0],['scope'=>'app'])],$destinations->desired('app','fr',$id));


            $reconcile = fn (string $scope) => $this->connection->transactional(fn () => $journal->reconcileInTransaction($scope,'fr',$id));
            $reconcile('front');
            $reconcile('app');
            $attempts = $this->connection->fetchAllAssociative('SELECT * FROM symsvel_content_public_projections ORDER BY slot');
            self::assertCount(4,$attempts);
            $projectionId = array_column($attempts,'id','slot')['thumbnail'];
            self::assertCount(2,$journal->destinations($projectionId));
            $reconcile('app');
            self::assertCount(2,$journal->destinations($projectionId));
            self::assertSame('reserved',$journal->find($projectionId)['state']);
            $refuseMaintenance();
            self::assertSame([],glob($root.'/public/*'));
            $publicApi=new PublicContentsController($this->exposure,
                new EditorialPublicImages($this->connection,new StorageUrlResolver('https://cdn.example.test/media')));
            $pendingPage=$body($publicApi->identity('front','fr',$id))['data'];
            self::assertSame([], $pendingPage['attachments'][0]['variants']);
            $this->connection->transactional(fn () => $journal->claimInTransaction($projectionId));
            try {
                $this->connection->transactional(fn () => $journal->claimInTransaction($projectionId));
                self::fail('A committed claim must not be replayed.');
            } catch (\DomainException) {}
            $publisher->prepare($intent,'thumbnail',$projectionId);
            $public = $publisher->publishAuthorized($projectionId);
            // Crash window: native ready, business claim not acknowledged.
            self::assertSame('publishing',$recovery->inspect($projectionId)['attempt']['state']);
            self::assertSame(RecoveryStatus::VERIFIED,$recovery->inspect($projectionId)['native']['public']);
            self::assertCount(4,$journal->attemptIds());
            $abandonedId = array_column($attempts,'id','slot')['list'];
            $this->connection->transactional(fn () => $journal->claimInTransaction($abandonedId));
            $publisher->prepare($intent,'list',$abandonedId);
            self::assertSame('prepared',$recovery->inspect($abandonedId)['native']['state']);
            try {
                $recovery->stageAbandonedCreation($abandonedId);
                self::fail('A still-authorized destination must not be abandoned.');
            } catch (\DomainException) {}

            $this->exposure->change($id,'front','hidden',1);
            self::assertSame([],$destinations->desired('front','fr',$id));
            try {
                $recovery->recoverAuthorizedCreation($projectionId);
                self::fail('Stale destination evidence is not publication authority.');
            } catch (\DomainException) {}
            $reconcile('front');
            self::assertCount(1,$journal->destinations($projectionId));
            $recovery->recoverAuthorizedCreation($projectionId);
            self::assertSame('ready',$journal->find($projectionId)['state']);
            try {
                $this->connection->transactional(fn () => $journal->stageWithdrawalInTransaction($projectionId));
                self::fail('App still owns a destination.');
            } catch (\DomainException) {}
            self::assertSame('ready',$journal->find($projectionId)['state']);
            self::assertNotNull($native->find($projectionId));

            $this->repository->saveDraft($id,'fr',2,'Cover','<p>Text</p>',attachments:[],cover:$upload);
            self::assertSame([array_replace($gallery[0],['scope'=>'app'])],$destinations->desired('app','fr',$id));
            $this->repository->publish($id,'fr',3,3);
            $cover = $destinations->desired('app','fr',$id);
            self::assertCount(1,$cover);
            self::assertSame(3,$cover[0]['revision']);
            self::assertSame('cover',$cover[0]['usage']);
            self::assertSame(['cover'=>'cover'],$cover[0]['slots']);
            $coverDownloads=new ContentsDocumentsController($this->gate,$editorial,$this->exposure,
                new DocumentResponseFactory($service),$this->languages,new NullLogger());
            self::assertSame(404,$coverDownloads->publishedCover('app','fr',$id,3,$upload)->getStatusCode());
            self::assertNotSame($intent,$cover[0]['generationId']);
            $reconcile('app');
            self::assertSame([],$journal->destinations($projectionId));
            $deletion = $this->connection->transactional(fn () => $journal->stageWithdrawalInTransaction($projectionId));
            self::assertSame('withdrawing',$journal->find($projectionId)['state']);
            self::assertSame($projectionId,$deletion->id);
            self::assertNull($native->find($projectionId));
            self::assertNotNull($repository->findDeletion($projectionId));
            $publisher->deleteWithdrawnBytes($deletion);
            // Crash window: unlink succeeded but both journals remain.
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspect($projectionId)['withdrawal']);
            try {
                $recovery->resumeWithdrawal($projectionId);
                self::fail('Missing is not verified absence.');
            } catch (\DomainException) {}
            self::assertNotNull($journal->find($projectionId));
            self::assertFileDoesNotExist($root.'/public/'.$public->document->storageKey);
            $recovery->resumeWithdrawal($projectionId,true);
            $recovery->stageAbandonedCreation($abandonedId);
            self::assertSame('withdrawing',$journal->find($abandonedId)['state']);
            self::assertNotNull($repository->findDeletion($abandonedId));
            $recovery->resumeWithdrawal($abandonedId,true);
            self::assertNull($journal->find($abandonedId));
            self::assertNull($journal->find($projectionId));
            self::assertNull($repository->findDeletion($projectionId));
            self::assertNotNull($generations->find($intent));
            self::assertNotNull($editorial->ownedDocument($id,'fr',$upload));

            $this->repository->unpublish($id,'fr',4,3);
            self::assertSame([],$destinations->desired('app','fr',$id));
            $reconcile('app');
            self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_destinations'));
            // Unused attempts remain durable, never silently forgotten.
            self::assertSame(3,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections'));
            self::assertSame([],glob($root.'/public/image-projections/*'));

            // Independent PHP process, same volume, must not enter the callback.
            $lock->run(function () use ($root): void {
                $code = 'require $argv[1]; try { (new \SymSvel\Module\Contents\Publication\EditorialPublicationLock($argv[2]))->run(static fn () => exit(9)); } catch (\DomainException) { exit(0); } exit(8);';
                $process = proc_open([PHP_BINARY,'-r',$code,dirname(__DIR__,3).'/vendor/autoload.php',$root],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                self::assertIsResource($process);
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0,proc_close($process),$stdout.$stderr);
            });
            self::assertSame('released',(new EditorialPublicationLock($root))->run(static fn () => 'released'));

            $publication->synchronize($id,'fr');
            self::assertSame([],$journal->attemptsForContent($id));
            $journal->assertMaintenanceConsistent();
            $controller = new BoContentsController($this->gate,$this->repository,new ContentCatalogue([]),
                new EditorialHtml(),$this->languages,$this->exposure,$publication);
            $payload=['generation'=>5,'title'=>'Gallery','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>'',
                'attachments'=>[$upload],'cover_id'=>null];
            // Existing ACLs and CAS are still enforced before any projection.
            self::assertSame(403,$controller->draft(self::request($payload),$id,'fr',true)->getStatusCode());
            self::assertSame([],$journal->attemptsForContent($id));
            $this->grants=['edit','list','publish'];
            self::assertTrue(rename($root.'/system',$root.'/system-offline'));
            try {
                self::assertSame(200,$controller->index(Request::create('/'))->getStatusCode());
                self::assertTrue($body($controller->context(Request::create('/'),$this->settings))['data']['managedImages']);
                $refused=$controller->draft(self::request($payload),$id,'fr',true);
                self::assertSame(503,$refused->getStatusCode());
                self::assertSame('unavailable',$body($refused)['error']['code']);
                self::assertSame([],$journal->attemptsForContent($id));
                self::assertDirectoryDoesNotExist($root.'/system');
            } finally {
                rename($root.'/system-offline',$root.'/system');
            }
            self::assertSame(409,$controller->draft(self::request(array_replace($payload,['generation'=>4])),$id,'fr',true)->getStatusCode());
            self::assertSame([],$journal->attemptsForContent($id));
            $response=$controller->draft(self::request($payload),$id,'fr',true);
            self::assertSame(200,$response->getStatusCode());
            self::assertSame(7,$body($response)['data']['generation']);
            $published = $journal->attemptsForContent($id);
            self::assertCount(4,$published);
            self::assertSame(['ready'],array_values(array_unique(array_column($published,'state'))));
            $modalId = array_column($published,'id','slot')['modal'];
            $publicPage=$body($publicApi->identity('app','fr',$id))['data'];
            $publicVariants=$publicPage['attachments'][0]['variants'];
            self::assertCount(4,$publicVariants);
            self::assertSame('https://cdn.example.test/media/'.$native->find($modalId)->document->storageKey,$publicVariants['modal']);
            self::assertSame(404,$publicApi->identity('app','en',$id)->getStatusCode());
            $downloads=new ContentsDocumentsController($this->gate,$editorial,$this->exposure,
                new DocumentResponseFactory($service),$this->languages,new NullLogger());
            self::assertSame(404,$downloads->published('app','fr',$id,6,$upload)->getStatusCode());
            self::assertTrue($native->find($modalId)->reencodedOriginal);
            self::assertNotSame($editorial->ownedDocument($id,'fr',$upload)->id,$modalId);
            self::assertCount(4,glob($root.'/public/image-projections/*'));
            self::assertSame(200,$controller->draft(self::request(array_replace($payload,
                ['generation'=>0,'title'=>'English'])),$id,'en',true)->getStatusCode());
            // EN is not public until the language catalogue allows it.
            $publication->synchronize($id,'fr');
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertCount(1,$journal->destinations($modalId));
            $this->languages->update('en',true,false);
            $this->settings->set('languages.multilingual','1');
            $this->settings->flush();
            // No manual reconciliation after either native write.
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertCount(2,$journal->destinations($modalId));
            self::assertSame($publicVariants,$body($publicApi->identity('app','en',$id))['data']['attachments'][0]['variants']);
            $this->languages->update('en',false,true);
            self::assertSame(404,$publicApi->identity('app','en',$id)->getStatusCode());
            self::assertCount(1,$journal->destinations($modalId));
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertCount(4,glob($root.'/public/image-projections/*'));
            $this->languages->update('en',true,false);
            self::assertCount(2,$journal->destinations($modalId));
            $this->settings->set('languages.multilingual','0');
            $this->settings->flush();
            self::assertCount(1,$journal->destinations($modalId));
            self::assertSame($published,$journal->attemptsForContent($id));
            $this->settings->set('languages.multilingual','1');
            $this->settings->flush();
            self::assertCount(2,$journal->destinations($modalId));
            // An independently committed connection cannot join this write.
            try {
                $languageParticipant->write($this->languageDb,static fn () => throw new \LogicException('must not execute'));
                self::fail('Mismatched connection accepted.');
            } catch (\LogicException $error) {
                self::assertSame('contents.documents.active_transaction',$error->getMessage());
            }
            self::assertSame(200,$controller->exposure(self::request(['generation'=>2,'visibility'=>'public']),$id,'front')->getStatusCode());
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertCount(4,$journal->destinations($modalId));
            $journal->assertMaintenanceConsistent();
            $beforeFiles=glob($root.'/public/image-projections/*');
            $beforeDigests=array_map(static fn (string $file): string => hash_file('sha256',$file),$beforeFiles);
            // Model a maintenance-only SQL eligibility change while the
            // existing SQL checkpoint can still be rolled back. No I/O.
            $this->connection->beginTransaction();
            try {
                $this->connection->executeStatement(
                    'UPDATE symsvel_content_exposure SET visibility = ? WHERE content_id = ? AND scope = ?',
                    ['hidden',$id,'front'],
                );
                $refuseMaintenance();
                self::assertSame($published,$journal->attemptsForContent($id));
                self::assertCount(4,$journal->destinations($modalId));
            } finally { $this->connection->rollBack(); }
            $journal->assertMaintenanceConsistent();
            // The reverse direction matters: a missing exact destination
            // is rejected even when the shared native file is still ready.
            $this->connection->beginTransaction();
            try {
                $this->connection->delete('symsvel_content_public_destinations',
                    ['projection_id'=>$modalId,'scope'=>'front','locale'=>'en']);
                $refuseMaintenance();
            } finally { $this->connection->rollBack(); }
            $journal->assertMaintenanceConsistent();
            self::assertSame($beforeFiles,glob($root.'/public/image-projections/*'));
            self::assertSame($beforeDigests,array_map(static fn (string $file): string => hash_file('sha256',$file),$beforeFiles));
            self::assertSame(200,$controller->unpublish(self::request(['generation'=>2,'published_revision'=>1]),$id,'en')->getStatusCode());
            self::assertCount(2,$journal->destinations($modalId));
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertCount(4,glob($root.'/public/image-projections/*'));
            self::assertSame(200,$controller->publish(self::request(['generation'=>3,'draft_revision'=>1]),$id,'en')->getStatusCode());
            self::assertCount(4,$journal->destinations($modalId));
            self::assertSame($published,$journal->attemptsForContent($id));
            self::assertSame(200,$controller->exposure(self::request(['generation'=>1,'visibility'=>'hidden']),$id,'app')->getStatusCode());
            self::assertCount(2,$journal->destinations($modalId));
            self::assertCount(4,glob($root.'/public/image-projections/*'));
            $section = $this->repository->create('section');
            // EN is now the sole public destination; disabling it must
            // withdraw all four files automatically, not merely hide the API.
            self::assertSame(200,$controller->unpublish(self::request(['generation'=>7,'published_revision'=>6]),$id,'fr')->getStatusCode());
            self::assertCount(1,$journal->destinations($modalId));
            $this->languages->update('en',false,true);
            self::assertSame([],$journal->attemptsForContent($id));
            self::assertSame([],glob($root.'/public/image-projections/*'));
            $this->languages->update('en',true,false);
            $reopened=$journal->attemptsForContent($id);
            self::assertCount(4,$reopened);
            self::assertNotContains($modalId,array_column($reopened,'id'));
            $this->settings->set('languages.multilingual','0');
            $this->settings->flush();
            self::assertSame([],$journal->attemptsForContent($id));
            self::assertSame([],glob($root.'/public/image-projections/*'));
            $this->settings->set('languages.multilingual','1');
            $this->settings->flush();
            self::assertCount(4,$journal->attemptsForContent($id));
            // Real post-commit storage failure: the first public file is
            // independently removed, but metadata still records it ready.
            $first=$journal->attemptsForContent($id)[0]['id'];
            $fileToWithdraw=$native->find($first)->document->storageKey;
            self::assertTrue(unlink($root.'/public/'.$fileToWithdraw));
            $failed=$controller->exposure(self::request(['generation'=>3,'visibility'=>'hidden']),$id,'front');
            self::assertSame(503,$failed->getStatusCode());
            self::assertSame(['error'=>['code'=>'committed_write_incomplete']],$body($failed));
            self::assertTrue($failed->headers->hasCacheControlDirective('no-store'));
            self::assertSame('hidden',$this->exposure->settings($id)['front']['visibility']);
            self::assertSame(4,$this->exposure->settings($id)['front']['generation']);
            self::assertSame('withdrawing',$journal->find($first)['state']);
            self::assertNotNull($repository->findDeletion($first));
            self::assertSame([],$journal->destinations($first));
            $refuseMaintenance();
            // Explicit verified-absence recovery, then reconcile the
            // remaining retained obligations; never replay the old CAS.
            $recovery->resumeWithdrawal($first,true);
            $publication->synchronize($id,'en');
            self::assertSame([],$journal->attemptsForContent($id));
            self::assertSame([],glob($root.'/public/image-projections/*'));
            self::assertSame(200,$controller->exposure(self::request(['generation'=>4,'visibility'=>'public']),$id,'front')->getStatusCode());
            self::assertCount(4,$journal->attemptsForContent($id));
            $journal->assertMaintenanceConsistent();
            $this->repository->move($id,$section,null,$this->repository->structureGeneration());
            $structure = $this->repository->structureGeneration();
            $deleted=$controller->delete(self::request(['strategy'=>'trash','target'=>null,'generation'=>$structure]),$section);
            self::assertSame(200,$deleted->getStatusCode());
            $nextStructure=$body($deleted)['data']['generation'];
            self::assertSame($structure+1,$nextStructure);
            self::assertTrue($this->repository->isTrashed($id));
            self::assertSame([],$journal->attemptsForContent($id));
            self::assertSame([],glob($root.'/public/image-projections/*'));
            self::assertNull($editorial->ownedDocument($id,'fr',$upload));
            self::assertSame(200,$controller->restoreTrash(self::request(['generation'=>$nextStructure]),$section)->getStatusCode());
            self::assertNotNull($editorial->ownedDocument($id,'fr',$upload));
            self::assertSame([],$destinations->desired('front','fr',$id));
            $journal->assertMaintenanceConsistent();

            $cancel = $body($api->upload($file(),$id,'fr','gallery'))['data'];
            $this->actorId = 2;
            self::assertSame(409,$api->cancel(Request::create('/','DELETE'),$id,'fr',$cancel['uploadId'],'gallery',$cancel['confirmationId'])->getStatusCode());
            $this->actorId = 1;
            self::assertSame(200,$api->cancel(Request::create('/','DELETE'),$id,'fr',$cancel['uploadId'],'gallery',$cancel['confirmationId'])->getStatusCode());
            self::assertNull($editorial->ownedOriginal($id,'fr',$cancel['uploadId']));
            self::assertSame([], $confirmations->attemptIds());
            $direct = $api->upload($file(),$id,'fr','cover');
            self::assertSame(201,$direct->getStatusCode());
            self::assertSame('ready',$body($direct)['data']['status']);
            self::assertSame([],glob($root.'/public/image-projections/*'));
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testDocumentApiUsesExactRevisionScopeAndLanguage(): void
    {
        $root = sys_get_temp_dir().'/symsvel-contents-http-'.bin2hex(random_bytes(12));
        mkdir($root,0700);
        try {
            $storage = new LocalStorageOperator($root);
            $repository = new DocumentRepository($this->connection);
            $service = new DocumentService($repository,$storage,new StorageUrlResolver('https://cdn.example.test'));
            $editorial = new EditorialDocuments($this->connection,$this->repository,$service,new DocumentRecovery($repository,$storage));
            $api = new ContentsDocumentsController($this->gate,$editorial,$this->exposure,new DocumentResponseFactory($service),$this->languages,new NullLogger());
            $id = $this->repository->create('page');
            $this->repository->addLocale($id,'fr','documents');
            $this->repository->setRevisionMode($id,true,0);
            $other = $this->repository->create('page');
            $this->repository->addLocale($other,'fr','other-documents');
            $path = $root.'/upload.txt';
            file_put_contents($path,'Editorial attachment.');
            $request = Request::create('/','POST',[],[],['file'=>new UploadedFile($path,'notice.txt','text/plain',UPLOAD_ERR_OK,true)]);
            self::assertSame(403,$api->upload($request,$id,'fr')->getStatusCode());
            $this->grants = ['edit','list','publish'];
            $imagePath=$root.'/image.png';
            file_put_contents($imagePath,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true));
            $imageRequest=Request::create('/','POST',[],[],['file'=>new UploadedFile($imagePath,'notice.txt','text/plain',UPLOAD_ERR_OK,true)]);
            self::assertSame(400,$api->upload($imageRequest,$id,'fr')->getStatusCode());
            self::assertSame([],$editorial->reservations());
            $response = $api->upload($request,$id,'fr');
            self::assertSame(201,$response->getStatusCode());
            $item = json_decode($response->getContent(),true)['data'];
            $upload = $item['id'];
            self::assertSame(['id','originalName','mimeType','size','visibility'],array_keys($item));
            self::assertSame([$item],json_decode($api->index(Request::create('/'),$id,'fr')->getContent(),true)['data']);
            self::assertSame(404,$api->read(Request::create('/'),$other,'fr',$upload,'download')->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,1,$upload)->getStatusCode());
            $draft = ['generation'=>0,'title'=>'Help','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>'','attachments'=>[$upload]];
            self::assertSame(200,$this->controller->draft(self::request($draft),$id,'fr')->getStatusCode());
            self::assertSame([$upload],$this->repository->attachmentIds($id,'fr',1));
            self::assertSame([$item],json_decode($this->controller->revision(Request::create('/'),$id,'fr',1)->getContent(),true)['data']['attachments']);
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>1,'draft_revision'=>1]),$id,'fr')->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,1,$upload)->getStatusCode());
            $this->exposure->change($id,'front','public',0);
            self::assertSame([$item],$this->exposure->byId('front','fr',$id)['attachments']);
            self::assertSame(404,$api->published('app','fr',$id,1,$upload)->getStatusCode());
            self::assertSame(404,$api->published('front','en',$id,1,$upload)->getStatusCode());
            $download = $api->published('front','fr',$id,1,$upload);
            self::assertSame(200,$download->getStatusCode());
            self::assertSame('application/octet-stream',$download->headers->get('Content-Type'));
            self::assertStringContainsString('no-store',$download->headers->get('Cache-Control'));
            self::assertStringContainsString('attachment',$download->headers->get('Content-Disposition'));
            ob_start();
            try { $download->sendContent(); self::assertSame('Editorial attachment.',ob_get_contents()); }
            finally { ob_end_clean(); }
            self::assertSame(200,$this->controller->draft(self::request(array_replace($draft,['generation'=>2,'attachments'=>[]])),$id,'fr')->getStatusCode());
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>3,'draft_revision'=>3]),$id,'fr')->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,1,$upload)->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,3,$upload)->getStatusCode());
            self::assertSame([$item],$this->repository->attachments($id,'fr',1));
            // Withdrawal revokes all public destinations for this locale,
            // retaining the immutable revision and its historical documents.
            $this->grants = ['list','edit'];
            $withdraw = self::request(['generation'=>4,'published_revision'=>3]);
            self::assertSame(403,$this->controller->unpublish($withdraw,$id,'fr')->getStatusCode());
            $this->grants = ['list','edit','publish'];
            self::assertSame(409,$this->controller->unpublish(self::request(['generation'=>3,'published_revision'=>3]),$id,'fr')->getStatusCode());
            // Restore the document-bearing revision, then publish it.
            self::assertSame(200,$this->controller->restore(self::request(['generation'=>4,'revision'=>1]),$id,'fr')->getStatusCode());
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>5,'draft_revision'=>5]),$id,'fr')->getStatusCode());
            $this->exposure->change($id,'app','public',0);
            self::assertSame(200,$api->published('front','fr',$id,5,$upload)->getStatusCode());
            self::assertSame(200,$api->published('app','fr',$id,5,$upload)->getStatusCode());
            self::assertSame(200,$this->controller->unpublish(self::request(['generation'=>6,'published_revision'=>5]),$id,'fr')->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,5,$upload)->getStatusCode());
            self::assertSame(404,$api->published('app','fr',$id,5,$upload)->getStatusCode());
            self::assertNull($this->exposure->bySlug('front','fr','documents'));
            self::assertSame([],$this->exposure->publicLinks('front','fr',[$id]));
            self::assertSame([$item],$this->repository->attachments($id,'fr',5));
            self::assertSame(5,$this->repository->state($id,'fr')['state']->draftRevision);
            $this->grants = [];
            self::assertSame(403,$api->read(Request::create('/'),$id,'fr',$upload,'download')->getStatusCode());
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
            rmdir($root);
        }
    }

    public function testCoverIsAnImmutableExactRevisionImage(): void
    {
        $root = sys_get_temp_dir().'/symsvel-contents-cover-'.bin2hex(random_bytes(12));
        mkdir($root,0700);
        try {
            $storage = new LocalStorageOperator($root);
            $repository = new DocumentRepository($this->connection);
            $service = new DocumentService($repository,$storage,new StorageUrlResolver('https://cdn.example.test'));
            $editorial = new EditorialDocuments($this->connection,$this->repository,$service,new DocumentRecovery($repository,$storage));
            $api = new ContentsDocumentsController($this->gate,$editorial,$this->exposure,new DocumentResponseFactory($service),$this->languages,new NullLogger());
            $id = $this->repository->create('section');
            $this->repository->addLocale($id,'fr','cover');
            $this->repository->addLocale($id,'en','cover');
            $this->repository->setRevisionMode($id,true,0);
            $other = $this->repository->create('page');
            $this->repository->addLocale($other,'fr','other-cover');
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true);
            file_put_contents($root.'/cover.png',$png);
            file_put_contents($root.'/text.txt','Not an image');
            $cover = DatabaseFixture::legacyImage($this->connection,$editorial,$id,'fr',new UploadedFile($root.'/cover.png','cover.png','image/png',UPLOAD_ERR_OK,true));
            $text = $editorial->upload($id,'fr',new UploadedFile($root.'/text.txt','text.txt','text/plain',UPLOAD_ERR_OK,true));
            $this->grants = ['list','edit','publish'];
            $draft = ['generation'=>0,'title'=>'Cover','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>'','cover_id'=>$cover];
            self::assertSame(400,$this->controller->draft(self::request($draft+['image_metadata'=>[['id'=>$text,'name'=>'bad.png','alt'=>'']]]),$id,'fr')->getStatusCode());
            self::assertSame(400,$this->controller->draft(self::request(array_replace($draft,['cover_id'=>$text])),$id,'fr')->getStatusCode());
            self::assertSame(400,$this->controller->draft(self::request($draft),$other,'fr')->getStatusCode());
            self::assertSame(200,$this->controller->draft(self::request($draft),$id,'en')->getStatusCode());
            self::assertSame($cover,$this->repository->coverId($id,'en',1));
            self::assertSame(200,$api->read(Request::create('/'),$id,'en',$cover,'preview')->getStatusCode());
            self::assertSame(0,$this->repository->state($id,'fr')['generation']);
            self::assertSame(400,$this->controller->draft(self::request($draft+['attachments'=>[$cover,$cover]]),$id,'fr')->getStatusCode());
            self::assertSame(0,$this->repository->state($id,'fr')['generation']);
            self::assertSame(200,$this->controller->draft(self::request($draft+['attachments'=>[$cover],'image_metadata'=>[['id'=>$cover,'name'=>'Renamed.png','alt'=>'Description']]]),$id,'fr')->getStatusCode());
            self::assertSame('Renamed.png',$this->repository->cover($id,'fr',1)['displayName']);
            self::assertSame([],$this->repository->attachmentIds($id,'fr',1));
            self::assertSame($cover,$this->repository->cover($id,'fr',1)['id']);
            self::assertSame([],$this->repository->attachments($id,'fr',1));
            self::assertSame($cover,json_decode($this->controller->revision(Request::create('/'),$id,'fr',1)->getContent(),true)['data']['cover_id']);
            $this->exposure->change($id,'front','public',0);
            self::assertSame(404,$api->publishedCover('front','fr',$id,1,$cover)->getStatusCode());
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>1,'draft_revision'=>1]),$id,'fr')->getStatusCode());
            self::assertSame($cover,$this->exposure->byId('front','fr',$id)['cover']['id']);
            self::assertSame('Description',$this->exposure->byId('front','fr',$id)['cover']['alt']);
            self::assertSame(404,$api->publishedCover('app','fr',$id,1,$cover)->getStatusCode());
            self::assertSame(404,$api->publishedCover('front','en',$id,1,$cover)->getStatusCode());
            self::assertSame(404,$api->publishedCover('front','fr',$id,1,$text)->getStatusCode());
            self::assertSame(404,$api->published('front','fr',$id,1,$cover)->getStatusCode());
            $image=$api->publishedCover('front','fr',$id,1,$cover);
            self::assertSame(200,$image->getStatusCode());
            self::assertSame('image/png',$image->headers->get('Content-Type'));
            self::assertSame('cross-origin',$image->headers->get('Cross-Origin-Resource-Policy'));
            self::assertStringContainsString('no-store',$image->headers->get('Cache-Control'));
            self::assertStringContainsString('inline',$image->headers->get('Content-Disposition'));
            ob_start();
            try {$image->sendContent();self::assertSame($png,ob_get_contents());}
            finally {ob_end_clean();}
            $withoutCover=$draft;unset($withoutCover['cover_id']);$withoutCover['generation']=2;
            self::assertSame(200,$this->controller->draft(self::request($withoutCover),$id,'fr')->getStatusCode());
            self::assertSame($cover,$this->repository->coverId($id,'fr',3));
            self::assertSame(200,$this->controller->draft(self::request(array_replace($draft,['generation'=>3,'cover_id'=>null])),$id,'fr')->getStatusCode());
            self::assertSame($cover,$this->exposure->byId('front','fr',$id)['cover']['id']);
            self::assertSame('Description',$this->exposure->byId('front','fr',$id)['cover']['alt']);
            self::assertNull($this->repository->coverId($id,'fr',4));
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>4,'draft_revision'=>4]),$id,'fr')->getStatusCode());
            self::assertSame(404,$api->publishedCover('front','fr',$id,1,$cover)->getStatusCode());
            self::assertSame(404,$api->publishedCover('front','fr',$id,4,$cover)->getStatusCode());
            self::assertSame(200,$this->controller->restore(self::request(['generation'=>5,'revision'=>1]),$id,'fr')->getStatusCode());
            self::assertSame($cover,$this->repository->coverId($id,'fr',6));
            self::assertSame('Renamed.png',$this->repository->cover($id,'fr',6)['displayName']);
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>6,'draft_revision'=>6]),$id,'fr')->getStatusCode());
            self::assertSame(200,$api->publishedCover('front','fr',$id,6,$cover)->getStatusCode());
            self::assertSame(200,$this->controller->unpublish(self::request(['generation'=>7,'published_revision'=>6]),$id,'fr')->getStatusCode());
            self::assertSame(404,$api->publishedCover('front','fr',$id,6,$cover)->getStatusCode());
            self::assertSame($cover,$this->repository->coverId($id,'fr',1));

            // FAQ uses the same protected, revision-scoped cover contract.
            $faq = $this->repository->create('faq');
            $this->repository->addLocale($faq,'fr','faq-cover');
            file_put_contents($root.'/faq.png',$png);
            $faqCover = DatabaseFixture::legacyImage($this->connection,$editorial,$faq,'fr',new UploadedFile($root.'/faq.png','faq.png','image/png',UPLOAD_ERR_OK,true));
            $faqDraft = ['generation'=>0,'title'=>'FAQ','items'=>[['question'=>'Question?','answer'=>'Answer.']],'seo_title'=>'','seo_description'=>'','cover_id'=>$faqCover];
            self::assertSame(400,$this->controller->faqDraft(self::request(array_replace($faqDraft,['cover_id'=>$cover])),$faq,'fr')->getStatusCode());
            self::assertSame(200,$this->controller->faqDraft(self::request($faqDraft),$faq,'fr')->getStatusCode());
            self::assertSame($faqCover,$this->repository->coverId($faq,'fr',1));
            $this->exposure->change($faq,'front','public',0);
            self::assertSame(404,$api->publishedCover('front','fr',$faq,1,$faqCover)->getStatusCode());
            self::assertSame(200,$this->controller->publish(self::request(['generation'=>1,'draft_revision'=>1]),$faq,'fr')->getStatusCode());
            self::assertSame(200,$api->publishedCover('front','fr',$faq,1,$faqCover)->getStatusCode());
            $nextFaq = $faqDraft;unset($nextFaq['cover_id']);$nextFaq['generation']=2;
            self::assertSame(200,$this->controller->faqDraft(self::request($nextFaq),$faq,'fr')->getStatusCode());
            self::assertSame($faqCover,$this->repository->coverId($faq,'fr',3));
            self::assertSame(200,$this->controller->faqDraft(self::request(array_replace($faqDraft,['generation'=>3,'cover_id'=>null])),$faq,'fr',true)->getStatusCode());
            self::assertNull($this->repository->coverId($faq,'fr',4));
            self::assertSame(404,$api->publishedCover('front','fr',$faq,1,$faqCover)->getStatusCode());
            file_put_contents($root.'/unused.png',$png);
            $unused = DatabaseFixture::legacyImage($this->connection,$editorial,$id,'fr',new UploadedFile($root.'/unused.png','unused.png','image/png',UPLOAD_ERR_OK,true));
            $this->grants = ['list'];
            self::assertSame(403,$api->purge(Request::create('/','DELETE'),$id,'fr',$unused)->getStatusCode());
            $this->grants = ['list','edit','publish'];
            self::assertSame(404,$api->purge(Request::create('/','DELETE'),$other,'fr',$unused)->getStatusCode());
            self::assertSame(409,$api->purge(Request::create('/','DELETE'),$id,'fr',$cover)->getStatusCode());
            self::assertSame(200,$api->purge(Request::create('/','DELETE'),$id,'fr',$unused)->getStatusCode());
            self::assertSame(404,$api->read(Request::create('/'),$id,'fr',$unused,'preview')->getStatusCode());
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
            rmdir($root);
        }
    }

    public function testDeclaredIdentityProvisionAndPublicResolutionNeverPublishImplicitly(): void
    {
        $provider = new class implements ContentDefinitionProvider {
            public function definitions(): iterable
            {
                yield new ContentDefinition('gdpr.privacy_policy','legal',['app','front'],'bo.gdpr.privacyPolicy');
            }
        };
        $catalogue = new ContentCatalogue([$provider]);
        $synchronizer = new DeclaredContentSynchronizer($this->connection,$this->repository,$catalogue);
        $key = 'gdpr.privacy_policy';
        $id = $synchronizer->provision($key);
        self::assertNotNull($id);
        self::assertSame($id,$synchronizer->provision($key));
        self::assertNull($synchronizer->provision('unknown.page'));
        self::assertSame([], $this->repository->locales($id));
        $exposure = new ContentExposure($this->connection,$this->repository,$catalogue,$this->languages,new EditorialHtml());
        $controller = new PublicContentsController($exposure);
        self::assertSame(404,$controller->declared('front','fr',$key)->getStatusCode());
        $this->repository->addLocale($id,'fr','politique');
        $this->repository->saveDraft($id,'fr',0,'Privacy','<p>Policy</p>');
        $exposure->change($id,'front','public',0);
        self::assertSame(404,$controller->declared('front','fr',$key)->getStatusCode());
        $this->repository->publish($id,'fr',1,1);
        self::assertSame(200,$controller->declared('front','fr',$key)->getStatusCode());
        self::assertSame(404,$controller->declared('app','fr',$key)->getStatusCode());
        self::assertSame(404,$controller->declared('front','en',$key)->getStatusCode());
        self::assertSame(404,$controller->declared('front','fr','unknown.page')->getStatusCode());
        self::assertNull($this->exposure->byKey('front','fr',$key));
        self::assertSame($id,$synchronizer->provision($key));
        self::assertSame('Privacy',$this->repository->published($id,'fr')['title']);
    }

    public function testEditorialContextUsesNativeSettingAndPermissions(): void
    {
        $request = Request::create('/');
        self::assertSame(403,$this->controller->context($request,$this->settings)->getStatusCode());
        $this->grants = ['list','edit'];
        $context = json_decode($this->controller->context($request,$this->settings)->getContent(),true)['data'];
        self::assertFalse($context['multilingual']);
        self::assertTrue($context['canEdit']);
        self::assertFalse($context['managedImages']);
        self::assertTrue($context['canEditSource']);
        self::assertFalse($context['canPublish']);
        self::assertSame(['fr'],array_column(array_values(array_filter($context['languages'],static fn(array $row):bool=>$row['primary'])),'iso_code'));
        self::assertContains('en',array_column($context['languages'],'iso_code'));
        $this->settings->set('languages.multilingual','1');
        $this->settings->flush();
        $this->grants = ['list','publish'];
        $context = json_decode($this->controller->context($request,$this->settings)->getContent(),true)['data'];
        self::assertTrue($context['multilingual']);
        self::assertFalse($context['canEdit']);
        self::assertFalse($context['canEditSource']);
        self::assertTrue($context['canPublish']);
    }

    public function testSourceCapabilityRequiresDeveloperRoleAndEditPermission(): void
    {
        $request = Request::create('/?role=ROLE_DEV&canEditSource=true');
        foreach (['ROLE_ADMIN', 'ROLE_SUPER_ADMIN', 'ROLE_DEV'] as $role) {
            $this->actorRole = $role;
            $this->grants = ['list', 'edit', 'publish'];
            $data = json_decode($this->controller->context($request, $this->settings)->getContent(), true)['data'];
            self::assertTrue($data['canEdit']);
            self::assertSame($role === 'ROLE_DEV', $data['canEditSource']);
            $this->grants = ['list'];
            $data = json_decode($this->controller->context($request, $this->settings)->getContent(), true)['data'];
            self::assertFalse($data['canEditSource']);
        }
        // Hiding the source view is not a security boundary: all writes remain sanitized.
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'source-policy');
        foreach (['ROLE_ADMIN', 'ROLE_DEV'] as $generation => $role) {
            $this->actorRole = $role;
            $this->grants = ['edit', 'list'];
            $response = $this->controller->draft(self::request([
                'generation' => $generation,
                'title' => 'Text',
                'body' => '<p onclick="alert(1)"><strong>Safe</strong></p><script>alert(1)</script>',
                'seo_title' => '',
                'seo_description' => '',
            ]), $id, 'en');
            self::assertSame(200, $response->getStatusCode());
            $html = $this->repository->revision($id, 'en', $generation + 1)['body'];
            self::assertStringContainsString('<strong>Safe</strong>', $html);
            self::assertStringNotContainsString('onclick', $html);
            self::assertStringNotContainsString('<script', $html);
        }
    }

    private static function request(array $data): Request
    {
        return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array{LanguageCatalog, SettingManager, Connection} */
    private function services(?Connection $shared=null,iterable $languageParticipants=[],iterable $settingParticipants=[]): array
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('pdo_sqlite required.');
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
            isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = $shared ?? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($connection, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);

        $schema = new Schema();
        $table = $schema->createTable('symsvel_languages');
        $table->addColumn('iso_code', 'string', ['length' => 20]);
        $table->addColumn('name', 'string', ['length' => 150]);
        $table->addColumn('active', 'boolean', ['default' => false]);
        $table->addColumn('pre_open', 'boolean', ['default' => false]);
        $table->setPrimaryKey(['iso_code']);
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }
        foreach (['de' => 'Deutsch', 'en' => 'English', 'fr' => 'français'] as $code => $name) {
            $connection->insert('symsvel_languages', [
                'iso_code' => $code, 'name' => $name, 'active' => false, 'pre_open' => false,
            ],['active'=>\Doctrine\DBAL\ParameterType::BOOLEAN,'pre_open'=>\Doctrine\DBAL\ParameterType::BOOLEAN]);
        }

        $doctrineRegistry = $this->createMock(ManagerRegistry::class);
        $doctrineRegistry->method('getManagerForClass')->with(Setting::class)->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new LanguagesSettingDefinitionProvider(), 'languages', new SettingKeyQualifier());
        $registry->registerOwned(new ImagePolicyDefinitionProvider(), 'documents', new SettingKeyQualifier());
        $em->persist(new Setting(ImagePolicyDefinitionProvider::KEY));
        $em->flush();
        $settings = new SettingManager($registry, new SettingRepository($doctrineRegistry), $em,
            new SettingSecretCipher('test-secret'),$settingParticipants);
        return [new LanguageCatalog($connection, $settings,$languageParticipants), $settings, $connection,$em,$doctrineRegistry,$registry];
    }


}
