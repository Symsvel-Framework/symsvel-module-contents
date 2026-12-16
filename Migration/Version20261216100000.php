<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Install the candidate key before any dependent foreign key is changed. */
final class Version20261216100000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_content_uploads')->addUniqueIndex(
            ['content_id','id'],'uniq_content_upload_identity',
        );
    }

    public function down(Schema $schema): void
    {
        // The dependent foreign keys must have been rolled back first.
        $schema->getTable('symsvel_content_uploads')->dropIndex('uniq_content_upload_identity');
    }
}
