<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Share existing uploads by content identity without moving or copying files. */
final class Version20261216110000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $relations = [
            'symsvel_content_revision_documents'=>'fk_content_doc_upload',
            'symsvel_content_revision_covers'=>'fk_content_cover_upload',
            'symsvel_content_image_confirmations'=>'fk_content_image_confirmation_owner',
            'symsvel_content_public_destinations'=>'fk_content_public_destination_owner',
        ];
        // DBAL may order child FK alterations before parent indexes within
        // a single schema diff. The preceding migration installs the key.
        $this->abortIf(
            !$schema->getTable('symsvel_content_uploads')->hasIndex('uniq_content_upload_identity'),
            'Apply Version20261216100000 before changing media ownership constraints.',
        );
        foreach ($relations as $name=>$key) {
            $table = $schema->getTable($name);
            $table->removeForeignKey($key);
            $table->addForeignKeyConstraint('symsvel_content_uploads',['content_id','upload_id'],['content_id','id'],['onDelete'=>'RESTRICT'],$key);
        }
        // Revision relations already reference the exact locale via revision.
        $schema->getTable('symsvel_content_image_confirmations')->addForeignKeyConstraint(
            'symsvel_content_locales',['content_id','locale'],['content_id','locale'],['onDelete'=>'RESTRICT'],'fk_content_image_confirmation_locale',
        );
        $schema->getTable('symsvel_content_public_destinations')->addForeignKeyConstraint(
            'symsvel_content_locales',['content_id','locale'],['content_id','locale'],['onDelete'=>'RESTRICT'],'fk_content_public_destination_locale',
        );
    }

    public function down(Schema $schema): void
    {
        $relations = [
            'symsvel_content_revision_documents'=>'fk_content_doc_upload',
            'symsvel_content_revision_covers'=>'fk_content_cover_upload',
            'symsvel_content_image_confirmations'=>'fk_content_image_confirmation_owner',
            'symsvel_content_public_destinations'=>'fk_content_public_destination_owner',
        ];
        foreach ($relations as $name=>$key) {
            if ((int)$this->connection->fetchOne(
                'SELECT COUNT(*) FROM '.$name.' r JOIN symsvel_content_uploads u ON u.id = r.upload_id WHERE u.locale <> r.locale',
            ) > 0) {
                $this->throwIrreversibleMigrationException('Shared editorial media references must be retained.');
            }
        }
        $schema->getTable('symsvel_content_image_confirmations')->removeForeignKey('fk_content_image_confirmation_locale');
        $schema->getTable('symsvel_content_public_destinations')->removeForeignKey('fk_content_public_destination_locale');
        foreach ($relations as $name=>$key) {
            $table = $schema->getTable($name);
            $table->removeForeignKey($key);
            $table->addForeignKeyConstraint('symsvel_content_uploads',['content_id','locale','upload_id'],['content_id','locale','id'],['onDelete'=>'RESTRICT'],$key);
        }
    }
}
