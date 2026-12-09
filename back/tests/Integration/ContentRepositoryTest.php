<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DoctrineMigrations\Version20261207141000;
use DoctrineMigrations\Version20261207154000;
use DoctrineMigrations\Version20261207170000;
use DoctrineMigrations\Version20261207180000;
use DoctrineMigrations\Version20261208163000;
use DoctrineMigrations\Version20261208190000;
use DoctrineMigrations\Version20261209080000;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use Psr\Log\NullLogger;

final class ContentRepositoryTest extends TestCase
{
    private Connection $connection;
    private ContentRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new ContentRepository($this->connection);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
    }

    public function testPublishedSnapshotAndLocaleIsolation(): void
    {
        $id = $this->repository->create('legal', 'project.terms');
        $this->repository->addLocale($id, 'fr', 'cgu');
        $this->repository->addLocale($id, 'en', 'terms');
        self::assertNull($this->repository->published($id, 'fr'));
        self::assertSame(1, $this->repository->saveDraft($id, 'fr', 0, 'CGU', 'Ancienne version'));
        self::assertSame(2, $this->repository->publish($id, 'fr', 1, 1));
        self::assertSame(3, $this->repository->saveDraft($id, 'fr', 2, 'CGU', 'Nouvelle version'));
        self::assertSame('Ancienne version', $this->repository->published($id, 'fr')['body']);
        self::assertNull($this->repository->published($id, 'en'));
        self::assertSame(1, $this->repository->saveDraft($id, 'en', 0, 'Terms', 'English draft'));
        self::assertSame(4, $this->repository->publish($id, 'fr', 3, 3));
        self::assertSame('Nouvelle version', $this->repository->published($id, 'fr')['body']);
        self::assertSame('Ancienne version', $this->repository->revision($id, 'fr', 1)['body']);
        self::assertNull($this->repository->state($id, 'fr')['state']->draftRevision);
        self::assertNull($this->repository->published($id, 'en'));
    }

    public function testDirectPublicationUsesOneTransactionAndPreservesPreviousPublicationOnFailure(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'direct');
        self::assertSame(2, $this->repository->saveAndPublish($id, 'en', 0, 'First', 'Published'));
        self::assertSame(3, $this->repository->saveDraft($id, 'en', 2, 'Draft', 'Unpublished'));
        foreach ([2, 3] as $generation) {
            try {
                $this->repository->saveAndPublish($id, 'en', $generation, 'Invalid', 'Unpublished', attachments: [str_repeat('f', 32)]);
                self::fail('Expected stale generation or invalid attachment.');
            } catch (\DomainException | \InvalidArgumentException $error) {
                self::assertContains($error->getMessage(), ['contents.revision.conflict', 'contents.documents.invalid']);
            }
            self::assertSame(3, $this->repository->state($id, 'en')['generation']);
            self::assertSame(3, $this->repository->state($id, 'en')['state']->draftRevision);
            self::assertSame('Published', $this->repository->published($id, 'en')['body']);
            self::assertNull($this->repository->revision($id, 'en', 4));
        }
        self::assertSame(5, $this->repository->saveAndPublish($id, 'en', 3, 'Final', 'Updated'));
        self::assertSame('Updated', $this->repository->published($id, 'en')['body']);
        self::assertNull($this->repository->state($id, 'en')['state']->draftRevision);
        self::assertSame('Published', $this->repository->revision($id, 'en', 1)['body']);
    }

    public function testWithdrawalIsAtomicAndDoesNotDiscardDraftOrAnotherLocale(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'fr', 'aide');
        $this->repository->addLocale($id, 'en', 'help');
        $this->repository->saveDraft($id, 'fr', 0, 'Publié', 'First');
        $this->repository->publish($id, 'fr', 1, 1);
        $this->repository->saveDraft($id, 'fr', 2, 'Brouillon', 'Second');
        $this->repository->saveDraft($id, 'en', 0, 'Help', 'English');
        $this->repository->publish($id, 'en', 1, 1);
        foreach ([[2,1],[3,3]] as [$generation,$revision]) {
            try {
                $this->repository->unpublish($id,'fr',$generation,$revision);
                self::fail('Expected publication conflict.');
            } catch (\DomainException $error) {
                self::assertSame('contents.revision.conflict',$error->getMessage());
            }
        }
        self::assertSame(4,$this->repository->unpublish($id,'fr',3,1));
        self::assertNull($this->repository->published($id,'fr'));
        self::assertSame(3,$this->repository->state($id,'fr')['state']->draftRevision);
        self::assertSame('First',$this->repository->revision($id,'fr',1)['body']);
        self::assertSame('Help',$this->repository->published($id,'en')['title']);
        self::assertSame(5,$this->repository->publish($id,'fr',4,3));
        self::assertSame(6,$this->repository->unpublish($id,'fr',5,3));
        self::assertSame(3,$this->repository->state($id,'fr')['state']->draftRevision);
        self::assertCount(2,$this->repository->history($id,'fr'));
    }

    public function testListTitlesUsesWorkingRevisionAndSupportsFourLetterLanguage(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id,'abcd','four');
        $this->repository->addLocale($id,'fr','aide');
        $this->repository->saveDraft($id,'fr',0,'Ancien','Body');
        $this->repository->publish($id,'fr',1,1);
        $this->repository->saveDraft($id,'fr',2,'Nouveau','Draft body');
        $this->repository->saveDraft($id,'abcd',0,'Other','Body');
        $row = $this->repository->listWithTitles()[0];
        self::assertSame($id,$row['id']);
        self::assertSame(['abcd'=>'Other','fr'=>'Nouveau'],(array)$row['titles']);
        self::assertArrayNotHasKey('body',$row);
        self::assertSame('Ancien',$this->repository->published($id,'fr')['title']);
        self::assertSame([],$this->repository->listWithTitles($id));
    }

    public function testStaleWritesAndWrongDraftCannotReplaceState(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'help');
        $this->repository->saveDraft($id, 'en', 0, 'Help', 'Original');
        foreach ([
            fn () => $this->repository->saveDraft($id, 'en', 0, 'Help', 'Stale'),
            fn () => $this->repository->publish($id, 'en', 0, 1),
            fn () => $this->repository->publish($id, 'en', 1, 2),
        ] as $write) {
            try {
                $write();
                self::fail('Expected conflict');
            } catch (\DomainException $e) {
                self::assertSame('contents.revision.conflict', $e->getMessage());
            }
        }
        self::assertSame(1, $this->repository->state($id, 'en')['generation']);
        self::assertSame('Original', $this->repository->revision($id, 'en', 1)['body']);
        self::assertNull($this->repository->published($id, 'en'));
    }

    public function testFailedRevisionInsertRollsBackPointer(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'test');
        $this->repository->saveDraft($id, 'en', 0, 'First', 'Body');
        $this->connection->update('symsvel_content_locales', ['generation' => 0, 'draft_revision' => null], ['content_id' => $id, 'locale' => 'en']);
        try {
            $this->repository->saveDraft($id, 'en', 0, 'Duplicate', 'Body');
            self::fail('Expected duplicate revision');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(0, $this->repository->state($id, 'en')['generation']);
            self::assertNull($this->repository->state($id, 'en')['state']->draftRevision);
        }
    }

    public function testFaqColumnUpgradePreservesExistingEditorialData(): void
    {
        $id = $this->repository->create('page');
        $this->repository->addLocale($id, 'en', 'existing');
        $this->repository->saveDraft($id, 'en', 0, 'Existing', '<p>Body</p>');
        $this->repository->publish($id, 'en', 1, 1);
        $manager = $this->connection->createSchemaManager();
        $migration = new Version20261207170000($this->connection, new NullLogger());
        $from = $manager->introspectSchema();
        $to = clone $from;
        $migration->down($to);
        foreach ($this->connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($from, $to)) as $sql) {
            $this->connection->executeStatement($sql);
        }
        $from = $manager->introspectSchema();
        $to = clone $from;
        $migration->up($to);
        foreach ($this->connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($from, $to)) as $sql) {
            $this->connection->executeStatement($sql);
        }
        self::assertSame('Existing', $this->repository->published($id, 'en')['title']);
        self::assertNull($this->repository->published($id, 'en')['faq_items']);
        self::assertSame(2, $this->repository->state($id, 'en')['generation']);
    }

    public function testMigrationDownAndUp(): void
    {
        $manager = $this->connection->createSchemaManager();
        $from = $manager->introspectSchema();
        $to = clone $from;
        (new Version20261209080000($this->connection, new NullLogger()))->down($to);
        (new Version20261208190000($this->connection, new NullLogger()))->down($to);
        (new Version20261208163000($this->connection, new NullLogger()))->down($to);
        (new Version20261207180000($this->connection, new NullLogger()))->down($to);
        (new Version20261207170000($this->connection, new NullLogger()))->down($to);
        (new Version20261207154000($this->connection, new NullLogger()))->down($to);
        (new Version20261207141000($this->connection, new NullLogger()))->down($to);
        (new Version20261202140000($this->connection, new NullLogger()))->down($to);
        (new Version20261202120000($this->connection, new NullLogger()))->down($to);
        foreach ($this->connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($from, $to)) as $sql) {
            $this->connection->executeStatement($sql);
        }
        self::assertSame([], $manager->listTableNames());
        DatabaseFixture::migrate($this->connection);
        self::assertTrue($manager->tablesExist(['symsvel_content_revision_covers','symsvel_content_trash']));
        self::assertNotEmpty($this->repository->create('section'));
    }
}
