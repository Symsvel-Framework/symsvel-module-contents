<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207170000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_content_revisions')->addColumn('faq_items', 'text', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('symsvel_content_revisions')->dropColumn('faq_items');
    }
}
