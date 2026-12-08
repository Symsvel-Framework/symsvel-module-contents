<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208163000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $contents = $schema->getTable('symsvel_contents');
        $contents->addColumn('parent_id', 'string', ['length' => 32, 'notnull' => false]);
        $contents->addColumn('sort_order', 'integer', ['default' => 0]);
        $contents->addIndex(['parent_id', 'kind', 'sort_order', 'id'], 'idx_contents_structure');
        $contents->addForeignKeyConstraint('symsvel_contents', ['parent_id'], ['id'], [], 'fk_contents_parent');

        $state = $schema->createTable('symsvel_content_structure');
        $state->addColumn('id', 'integer');
        $state->addColumn('generation', 'integer');
        $state->setPrimaryKey(['id']);
    }

    public function down(Schema $schema): void
    {
        $contents = $schema->getTable('symsvel_contents');
        $contents->removeForeignKey('fk_contents_parent');
        $contents->dropIndex('idx_contents_structure');
        $contents->dropColumn('parent_id');
        $contents->dropColumn('sort_order');
        $schema->dropTable('symsvel_content_structure');
    }
}
