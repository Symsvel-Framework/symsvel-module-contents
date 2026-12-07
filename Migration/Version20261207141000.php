<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207141000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $content = $schema->createTable('symsvel_contents');
        $content->addColumn('id', 'string', ['length' => 32]);
        $content->addColumn('kind', 'string', ['length' => 16]);
        $content->addColumn('content_key', 'string', ['length' => 160, 'notnull' => false]);
        $content->setPrimaryKey(['id']);
        $content->addUniqueIndex(['content_key'], 'uniq_contents_key');

        $locale = $schema->createTable('symsvel_content_locales');
        $locale->addColumn('content_id', 'string', ['length' => 32]);
        $locale->addColumn('locale', 'string', ['length' => 20]);
        $locale->addColumn('slug', 'string', ['length' => 160]);
        $locale->addColumn('generation', 'integer');
        $locale->addColumn('draft_revision', 'integer', ['notnull' => false]);
        $locale->addColumn('published_revision', 'integer', ['notnull' => false]);
        $locale->setPrimaryKey(['content_id', 'locale']);
        $locale->addUniqueIndex(['locale', 'slug'], 'uniq_content_locale_slug');
        $locale->addForeignKeyConstraint('symsvel_contents', ['content_id'], ['id'], [], 'fk_content_locale_content');

        $revision = $schema->createTable('symsvel_content_revisions');
        $revision->addColumn('content_id', 'string', ['length' => 32]);
        $revision->addColumn('locale', 'string', ['length' => 20]);
        $revision->addColumn('revision', 'integer');
        $revision->addColumn('title', 'string', ['length' => 255]);
        $revision->addColumn('body', 'text');
        $revision->addColumn('seo_title', 'string', ['length' => 255]);
        $revision->addColumn('seo_description', 'text');
        $revision->addColumn('created_at', 'datetime_immutable');
        $revision->setPrimaryKey(['content_id', 'locale', 'revision']);
        $revision->addForeignKeyConstraint('symsvel_content_locales', ['content_id', 'locale'], ['content_id', 'locale'], [], 'fk_content_revision_locale');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_revisions');
        $schema->dropTable('symsvel_content_locales');
        $schema->dropTable('symsvel_contents');
    }
}
