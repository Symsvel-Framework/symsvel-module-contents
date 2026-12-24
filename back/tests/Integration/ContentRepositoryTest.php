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
use DoctrineMigrations\Version20261209160000;
use DoctrineMigrations\Version20261209180000;
use DoctrineMigrations\Version20261214080000;
use DoctrineMigrations\Version20261214103000;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use DoctrineMigrations\Version20261215070000;
use DoctrineMigrations\Version20261215160000;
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
        self::assertNull($this->repository->revision($id, 'fr', 1));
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
        self::assertNull($this->repository->revision($id, 'en', 1));
        self::assertNull($this->repository->revision($id, 'en', 3));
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
        self::assertNull($this->repository->revision($id,'fr',1));
        self::assertSame('Help',$this->repository->published($id,'en')['title']);
        self::assertSame(5,$this->repository->publish($id,'fr',4,3));
        self::assertSame(6,$this->repository->unpublish($id,'fr',5,3));
        self::assertSame(3,$this->repository->state($id,'fr')['state']->draftRevision);
        self::assertCount(1,$this->repository->history($id,'fr'));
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

    public function testRetentionKeepsOnlyPointersAndOfficialVersionsAndPrunesLegacyRowsOnWrite(): void
    {
        $r = $this->repository;
        $id = $r->create('page');
        $r->addLocale($id,'fr','retention-fr');
        $r->addLocale($id,'en','retention-en');
        $r->saveAndPublish($id,'en',0,'English','Other locale');
        $r->setRevisionMode($id,true,0 + $r->revisionMode($id)['revision_generation']);
        $r->saveAndPublish($id,'fr',0,'Official','Original');
        $r->saveDraft($id,'fr',2,'Discarded','Draft');
        $r->saveDraft($id,'fr',3,'Working','Draft');
        self::assertSame([4,1],array_column($r->history($id,'fr'),'revision'));
        $r->setRevisionMode($id,false,$r->revisionMode($id)['revision_generation'],true);
        $r->publish($id,'fr',4,4);
        $r->saveDraft($id,'fr',5,'Next draft','Body');
        self::assertSame([6,4,1],array_column($r->history($id,'fr'),'revision'));
        // Simulate an obsolete revision from an installation predating this policy.
        $legacy = $r->revision($id,'fr',4);
        $legacy['revision'] = 3;
        $this->connection->insert('symsvel_content_revisions',$legacy);
        try {
            $r->saveDraft($id,'fr',5,'Stale','Body');
            self::fail('Stale save must not prune anything.');
        } catch (\DomainException $error) {
            self::assertSame('contents.revision.conflict',$error->getMessage());
        }
        self::assertNotNull($r->revision($id,'fr',3));
        $r->saveAndPublish($id,'fr',6,'Ordinary','New public');
        self::assertSame([7,1],array_column($r->history($id,'fr'),'revision'));
        self::assertSame([1],array_column($r->officialVersions($id,'fr'),'revision'));
        self::assertSame('Original',$r->revision($id,'fr',1)['body']);
        self::assertSame('Other locale',$r->published($id,'en')['body']);
    }

    public function testOfficialVersionsAreOptionalAndRetainTheirNumberAcrossPolicyChanges(): void
    {
        $r = $this->repository;
        $id = $r->create('legal', 'project.terms');
        $r->addLocale($id, 'fr', 'terms-fr');
        $r->addLocale($id, 'en', 'terms-en');
        self::assertSame(['revision' => false, 'revision_generation' => 0], $r->revisionMode($id));
        $r->saveAndPublish($id, 'fr', 0, 'First', 'Ordinary');
        self::assertSame([], $r->officialVersions($id, 'fr'));
        $mode = $r->setRevisionMode($id, true, $r->revisionMode($id)['revision_generation']);
        self::assertTrue($mode['revision']);
        self::assertSame([], $r->officialVersions($id, 'fr'));
        self::assertSame(3, $r->publish($id, 'fr', 2, 1));
        $first = $r->officialVersions($id, 'fr')[0];
        self::assertSame(1, $first['version_number']);
        self::assertSame(1, $first['revision']);
        self::assertNotEmpty($first['published_at']);
        $r->publish($id, 'fr', 3, 1);
        self::assertSame([$first], $r->officialVersions($id, 'fr'));
        $r->saveDraft($id, 'fr', 4, 'Second', 'Draft');
        self::assertSame([$first], $r->officialVersions($id, 'fr'));
        $r->publish($id, 'fr', 5, 5);
        self::assertSame([2, 1], array_column($r->officialVersions($id, 'fr'), 'version_number'));
        self::assertSame([$first], $r->officialVersions($id, 'fr', 2));
        $r->saveAndPublish($id, 'en', 0, 'Terms', 'English');
        self::assertSame([1], array_column($r->officialVersions($id, 'en'), 'version_number'));
        $generation = $r->revisionMode($id)['revision_generation'];
        foreach ([[$generation, false], [$generation - 1, true]] as [$expected, $confirm]) {
            try {
                $r->setRevisionMode($id, false, $expected, $confirm);
                self::fail('Expected protected mode conflict.');
            } catch (\DomainException $error) {
                self::assertSame('contents.revision.conflict', $error->getMessage());
            }
        }
        self::assertTrue($r->revisionMode($id)['revision']);
        $r->setRevisionMode($id, false, $generation, true);
        $r->saveAndPublish($id, 'fr', 6, 'Third', 'Ordinary again');
        self::assertSame([2, 1], array_column($r->officialVersions($id, 'fr'), 'version_number'));
        $r->setRevisionMode($id, true, $r->revisionMode($id)['revision_generation']);
        $r->publish($id, 'fr', 8, 7);
        self::assertSame([3, 2, 1], array_column($r->officialVersions($id, 'fr'), 'version_number'));
        self::assertSame($first, $r->officialVersions($id, 'fr')[2]);
        $r->unpublish($id, 'fr', 9, 7);
        $r->publish($id, 'fr', 10, 7);
        self::assertSame([3, 2, 1], array_column($r->officialVersions($id, 'fr'), 'version_number'));
    }

    public function testOfficialVersionsSurviveTrashAndCannotBeRemovedByMigrationRollback(): void
    {
        $r = $this->repository;
        $id = $r->create('page');
        $r->addLocale($id, 'en', 'retained');
        $r->setRevisionMode($id, true, 0);
        $r->saveAndPublish($id, 'en', 0, 'Retained', 'Text');
        $versions = $r->officialVersions($id, 'en');
        $r->delete($id, 'trash', null, $r->structureGeneration());
        self::assertSame($versions, $r->officialVersions($id, 'en'));
        self::assertNull($r->published($id, 'en'));
        $this->expectException(\Doctrine\Migrations\Exception\IrreversibleMigration::class);
        (new Version20261209160000($this->connection, new NullLogger()))->down($this->connection->createSchemaManager()->introspectSchema());
    }

    public function testMigrationDownAndUp(): void
    {
        $manager = $this->connection->createSchemaManager();
        $from = $manager->introspectSchema();
        $to = clone $from;
        (new Version20261215160000($this->connection, new NullLogger()))->down($to);
        (new Version20261214103000($this->connection, new NullLogger()))->down($to);
        (new Version20261214080000($this->connection, new NullLogger()))->down($to);
        (new Version20261209180000($this->connection, new NullLogger()))->down($to);
        (new Version20261209160000($this->connection, new NullLogger()))->down($to);
        (new Version20261209080000($this->connection, new NullLogger()))->down($to);
        (new Version20261208190000($this->connection, new NullLogger()))->down($to);
        (new Version20261208163000($this->connection, new NullLogger()))->down($to);
        (new Version20261207180000($this->connection, new NullLogger()))->down($to);
        (new Version20261207170000($this->connection, new NullLogger()))->down($to);
        (new Version20261207154000($this->connection, new NullLogger()))->down($to);
        (new Version20261207141000($this->connection, new NullLogger()))->down($to);
        (new Version20261215070000($this->connection, new NullLogger()))->down($to);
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
