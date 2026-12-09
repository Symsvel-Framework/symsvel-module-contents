<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209080000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $trash=$schema->createTable('symsvel_content_trash');
        $trash->addColumn('content_id','string',['length'=>32]);
        $trash->addColumn('batch_id','string',['length'=>32]);
        $trash->addColumn('deleted_at','datetime_immutable');
        $trash->setPrimaryKey(['content_id']);
        $trash->addIndex(['batch_id','content_id']);
        $trash->addForeignKeyConstraint('symsvel_contents',['content_id'],['id'],[],'fk_content_trash_identity');
        $trash->addForeignKeyConstraint('symsvel_contents',['batch_id'],['id'],[],'fk_content_trash_batch');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_content_trash');
    }
}
