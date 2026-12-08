<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208190000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $cover = $schema->createTable('symsvel_content_revision_covers');
        $cover->addColumn('content_id', 'string', ['length' => 32]);
        $cover->addColumn('locale', 'string', ['length' => 20]);
        $cover->addColumn('revision', 'integer');
        $cover->addColumn('upload_id', 'string', ['length' => 32]);
        $cover->setPrimaryKey(['content_id', 'locale', 'revision']);
        $cover->addForeignKeyConstraint('symsvel_content_revisions', ['content_id', 'locale', 'revision'], ['content_id', 'locale', 'revision'], [], 'fk_content_cover_revision');
        $cover->addForeignKeyConstraint('symsvel_content_uploads', ['content_id', 'locale', 'upload_id'], ['content_id', 'locale', 'id'], [], 'fk_content_cover_upload');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_revision_covers');
    }
}
