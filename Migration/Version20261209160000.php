<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209160000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $content = $schema->getTable('symsvel_contents');
        $content->addColumn('revision', 'boolean', ['default' => false]);
        $content->addColumn('revision_generation', 'integer', ['default' => 0]);

        $version = $schema->createTable('symsvel_content_official_versions');
        $version->addColumn('content_id', 'string', ['length' => 32]);
        $version->addColumn('locale', 'string', ['length' => 20]);
        $version->addColumn('version_number', 'integer');
        $version->addColumn('revision', 'integer');
        $version->addColumn('published_at', 'datetime_immutable');
        $version->setPrimaryKey(['content_id', 'locale', 'version_number']);
        $version->addUniqueIndex(['content_id', 'locale', 'revision'], 'uniq_content_official_revision');
        $version->addForeignKeyConstraint('symsvel_content_revisions', ['content_id', 'locale', 'revision'], ['content_id', 'locale', 'revision'], [], 'fk_content_official_revision');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('symsvel_content_official_versions') &&
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_official_versions') > 0) {
            $this->throwIrreversibleMigrationException('Official content versions must be retained.');
        }
        $schema->dropTable('symsvel_content_official_versions');
        $content = $schema->getTable('symsvel_contents');
        $content->dropColumn('revision_generation');
        $content->dropColumn('revision');
    }
}
