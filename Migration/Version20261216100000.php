<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Install the candidate key without rebuilding the referenced uploads table. */
final class Version20261216100000 extends AbstractMigration
{
    public const TABLE = 'symsvel_content_uploads';
    public const INDEX = 'uniq_content_upload_identity';
    public const COLUMNS = ['content_id','id'];

    public function up(Schema $schema): void
    {
        // SQLite DBAL schema diffs rebuild a table on index changes. The
        // uploads table already has restrictive inbound foreign keys.
        // Generate only native index DDL, using the platform for every DB.
        $this->addSql($this->connection->getDatabasePlatform()->getCreateIndexSQL(
            new Index(self::INDEX,self::COLUMNS,true),self::TABLE,
        ));
    }

    public function down(Schema $schema): void
    {
        // The dependent foreign keys must have been rolled back first.
        $this->addSql($this->connection->getDatabasePlatform()->getDropIndexSQL(self::INDEX,self::TABLE));
    }
}
