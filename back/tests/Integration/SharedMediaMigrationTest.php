<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use DoctrineMigrations\Version20261216100000;
use DoctrineMigrations\Version20261216110000;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use SymSvel\Tooling\Module\ModuleMigrationCompiler;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;

final class SharedMediaMigrationTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUpgradeOfPopulatedSchemaRetainsFilesAndAllowsCrossLocaleReferences(): void
    {
        $connection = DatabaseFixture::connect();
        $root = sys_get_temp_dir().'/symsvel-media-migration-'.bin2hex(random_bytes(12));
        mkdir($root,0700);
        try {
            DatabaseFixture::migrate($connection,false);
            $contents = new ContentRepository($connection);
            $storage = new LocalStorageOperator($root);
            $native = new DocumentRepository($connection);
            $documents = new EditorialDocuments($connection,$contents,
                new DocumentService($native,$storage,new StorageUrlResolver('https://cdn.example.test')),
                new DocumentRecovery($native,$storage));
            $id = $contents->create('page');
            $contents->addLocale($id,'fr','source');
            $path = $root.'/source.png';
            file_put_contents($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/l8AAAAASUVORK5CYII=',true));
            $upload = DatabaseFixture::legacyImage($connection,$documents,$id,'fr',new UploadedFile($path,'source.png','image/png',UPLOAD_ERR_OK,true));
            $contents->saveAndPublish($id,'fr',0,'Source','Body',cover:$upload);
            $before = $documents->ownedDocument($id,'fr',$upload);
            self::assertNotNull($before);

            // Exercise the real DBAL schema diff on the existing populated
            // database, not just creation from a final in-memory schema.
            $manager = $connection->createSchemaManager();
            // The isolated process loads either the original classes or
            // Tooling's real generated classes (identical version names).
            $compilerPath=getenv('SYMSVEL_CONTENTS_MIGRATION_COMPILER');
            if ($compilerPath!==false && $compilerPath!=='') require_once $compilerPath;
            $compiler=($compilerPath!==false && $compilerPath!=='') ? new ModuleMigrationCompiler() : null;
            foreach (['Version20261216100000.php','Version20261216110000.php'] as $name) {
                $source=dirname(__DIR__,3).'/Migration/'.$name;
                if ($compiler===null) {
                    require_once $source;
                } else {
                    $compiled=$compiler->compile($root,[[
                        'module'=>'contents','name'=>$name,'path'=>$source,'sha256'=>hash_file('sha256',$source),
                    ]]);
                    require_once $compiled['path'];
                }
            }
            foreach ([
                new Version20261216100000($connection,new NullLogger()),
                new Version20261216110000($connection,new NullLogger()),
            ] as $migration) {
                // Introspect the actually applied schema before each version.
                // Keep the native DBAL order, as in production migrations.
                $from = $manager->introspectSchema();
                $to = clone $from;
                $migration->up($to);
                // Doctrine executes explicit planned SQL before schema-diff SQL.
                $diff = $manager->createComparator()->compareSchemas($from,$to);
                $alter = $connection->getDatabasePlatform()->getAlterSchemaSQL($diff);
                if ($migration instanceof Version20261216100000) {
                    self::assertSame([],$alter,'Index-only migration must never rebuild the parent table.');
                    self::assertCount(1,$migration->getSql());
                    self::assertStringStartsWith('CREATE UNIQUE INDEX',strtoupper($migration->getSql()[0]->getStatement()));
                }
                foreach ($migration->getSql() as $query) {
                    $connection->executeStatement($query->getStatement(),$query->getParameters(),$query->getTypes());
                }
                foreach ($alter as $sql) {
                    $connection->executeStatement($sql);
                }
                $index = $manager->introspectSchema()->getTable('symsvel_content_uploads')->getIndex('uniq_content_upload_identity');
                self::assertTrue($index->isUnique());
                self::assertSame(['content_id','id'],$index->getColumns());
                self::assertSame($upload,$contents->coverId($id,'fr',1));
                self::assertEquals($before,$documents->ownedDocument($id,'fr',$upload));
            }

            self::assertSame($upload,$contents->coverId($id,'fr',1));
            $contents->createTranslationDraft($id,'en','Translation','Body','','',null,false,'fr');
            self::assertSame($upload,$contents->coverId($id,'en',1));
            self::assertEquals($before,$documents->ownedDocument($id,'en',$upload));
            self::assertSame(1,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_uploads'));
            self::assertFileExists($root.'/private/'.$before->storageKey);
            try {
                (new Version20261216110000($connection,new NullLogger()))->down($manager->introspectSchema());
                self::fail('Rollback cannot discard a shared locale reference.');
            } catch (\Doctrine\Migrations\Exception\IrreversibleMigration) {}
            if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                self::assertSame(1,(int)$connection->fetchOne('PRAGMA foreign_keys'));
                self::assertSame([],$connection->fetchAllAssociative('PRAGMA foreign_key_check'));
            }
        } finally {
            DatabaseFixture::close($connection);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
}
