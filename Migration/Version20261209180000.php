<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209180000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_content_acceptances');
        $table->addColumn('subject_key', 'string', ['length' => 64]);
        $table->addColumn('content_id', 'string', ['length' => 32]);
        $table->addColumn('locale', 'string', ['length' => 20]);
        $table->addColumn('version_number', 'integer');
        $table->addColumn('accepted_at', 'datetime_immutable');
        $table->addColumn('snapshot', 'text');
        $table->addColumn('snapshot_sha256', 'string', ['length' => 64]);
        $table->setPrimaryKey(['subject_key', 'content_id', 'locale', 'version_number']);
        $table->addForeignKeyConstraint('symsvel_content_official_versions', ['content_id', 'locale', 'version_number'], ['content_id', 'locale', 'version_number'], [], 'fk_content_acceptance_version');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('symsvel_content_acceptances') &&
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_acceptances') > 0) {
            $this->throwIrreversibleMigrationException('Content acceptance evidence must be retained.');
        }
        $schema->dropTable('symsvel_content_acceptances');
    }
}
