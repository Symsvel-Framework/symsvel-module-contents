<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208163000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Never rebuild the existing identity table: SQLite cannot drop it while
        // editorial locales, revisions, exposure and documents still reference it.
        $positions = $schema->createTable('symsvel_content_positions');
        $positions->addColumn('content_id', 'string', ['length' => 32]);
        $positions->addColumn('parent_id', 'string', ['length' => 32, 'notnull' => false]);
        $positions->addColumn('sort_order', 'integer');
        $positions->setPrimaryKey(['content_id']);
        $positions->addIndex(['parent_id', 'sort_order', 'content_id'], 'idx_contents_structure');
        $positions->addForeignKeyConstraint('symsvel_contents', ['content_id'], ['id'], [], 'fk_contents_position');
        $positions->addForeignKeyConstraint('symsvel_contents', ['parent_id'], ['id'], [], 'fk_contents_parent');

        $state = $schema->createTable('symsvel_content_structure');
        $state->addColumn('id', 'integer');
        $state->addColumn('generation', 'integer');
        $state->setPrimaryKey(['id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_positions');
        $schema->dropTable('symsvel_content_structure');
    }
}
