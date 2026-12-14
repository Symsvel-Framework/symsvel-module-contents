<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214080000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_content_revisions')->addColumn('image_metadata', 'text', ['notnull'=>false]);
    }

    public function down(Schema $schema): void
    {
        if ((int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_revisions WHERE image_metadata IS NOT NULL') > 0) {
            $this->throwIrreversibleMigrationException('Editorial image metadata must be retained.');
        }
        $schema->getTable('symsvel_content_revisions')->dropColumn('image_metadata');
    }
}
