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
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Contents\Controller\BoContentsController;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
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
    private array $grants = [];

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new ContentRepository($this->connection);
        [$languages, , $this->languageDb] = $this->services();
        $languages->initializePrimary('fr');
        $languages->update('en', false, true);
        $gate = $this->createStub(BoAccessGate::class);
        $gate->method('check')->willReturnCallback(fn (Request $request, string $resource, string $action) =>
            $resource === 'contents' && in_array($action, $this->grants, true)
                ? new BoAccessDecision(200, 1, 'ROLE_DEV') : new BoAccessDecision(403));
        $this->controller = new BoContentsController($gate, $this->repository, new ContentCatalogue([]), new EditorialHtml(), $languages);
    }

    protected function tearDown(): void
    {
        if (isset($this->languageDb)) $this->languageDb->close();
        if (isset($this->connection)) DatabaseFixture::close($this->connection);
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

    private static function request(array $data): Request
    {
        return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array{LanguageCatalog, SettingManager, Connection} */
    private function services(): array
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('pdo_sqlite required.');
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
            isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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
            ]);
        }

        $doctrineRegistry = $this->createMock(ManagerRegistry::class);
        $doctrineRegistry->method('getManagerForClass')->with(Setting::class)->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new LanguagesSettingDefinitionProvider(), 'languages', new SettingKeyQualifier());
        $settings = new SettingManager($registry, new SettingRepository($doctrineRegistry), $em,
            new SettingSecretCipher('test-secret'));
        return [new LanguageCatalog($connection, $settings), $settings, $connection];
    }


}
