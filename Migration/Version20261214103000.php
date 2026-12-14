<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261214103000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_content_uploads')->addColumn('deleting_document_id','string',['length'=>32,'notnull'=>false]);
    }
    public function down(Schema $schema): void
    {
        if ((int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_uploads WHERE deleting_document_id IS NOT NULL') > 0) {
            $this->throwIrreversibleMigrationException('Unresolved image deletion intents must be retained.');
        }
        $schema->getTable('symsvel_content_uploads')->dropColumn('deleting_document_id');
    }
}
