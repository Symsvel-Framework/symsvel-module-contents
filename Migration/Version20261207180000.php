<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207180000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $upload = $schema->createTable('symsvel_content_uploads');
        $upload->addColumn('id', 'string', ['length' => 32]);
        $upload->addColumn('content_id', 'string', ['length' => 32]);
        $upload->addColumn('locale', 'string', ['length' => 20]);
        $upload->addColumn('document_id', 'string', ['length' => 32, 'notnull' => false]);
        $upload->addColumn('created_at', 'datetime_immutable');
        $upload->setPrimaryKey(['id']);
        $upload->addUniqueIndex(['content_id', 'locale', 'id'], 'uniq_content_upload_owner');
        $upload->addUniqueIndex(['document_id'], 'uniq_content_upload_doc');
        $upload->addForeignKeyConstraint('symsvel_content_locales', ['content_id', 'locale'], ['content_id', 'locale'], [], 'fk_content_upload_locale');
        $upload->addForeignKeyConstraint('symsvel_documents', ['document_id'], ['id'], [], 'fk_content_upload_document');

        $link = $schema->createTable('symsvel_content_revision_documents');
        $link->addColumn('content_id', 'string', ['length' => 32]);
        $link->addColumn('locale', 'string', ['length' => 20]);
        $link->addColumn('revision', 'integer');
        $link->addColumn('upload_id', 'string', ['length' => 32]);
        $link->addColumn('sort_order', 'integer');
        $link->setPrimaryKey(['content_id', 'locale', 'revision', 'upload_id']);
        $link->addUniqueIndex(['content_id', 'locale', 'revision', 'sort_order'], 'uniq_content_revision_doc_order');
        $link->addForeignKeyConstraint('symsvel_content_revisions', ['content_id', 'locale', 'revision'], ['content_id', 'locale', 'revision'], [], 'fk_content_doc_revision');
        $link->addForeignKeyConstraint('symsvel_content_uploads', ['content_id', 'locale', 'upload_id'], ['content_id', 'locale', 'id'], [], 'fk_content_doc_upload');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_revision_documents');
        $schema->dropTable('symsvel_content_uploads');
    }
}
