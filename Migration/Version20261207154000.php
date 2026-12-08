<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207154000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_content_exposure');
        $table->addColumn('content_id', 'string', ['length' => 32]);
        $table->addColumn('scope', 'string', ['length' => 8]);
        $table->addColumn('visibility', 'string', ['length' => 8]);
        $table->addColumn('generation', 'integer');
        $table->setPrimaryKey(['content_id', 'scope']);
        $table->addForeignKeyConstraint('symsvel_contents', ['content_id'], ['id'], [], 'fk_content_exposure_content');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_exposure');
    }
}
