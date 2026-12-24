<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215160000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // NULL preserves existing uploads. A non-null usage keeps a new
        // image unavailable until its exact initial generation is bound.
        $schema->getTable('symsvel_content_uploads')->addColumn('preparing_usage','string',['length'=>16,'notnull'=>false]);
        $schema->getTable('symsvel_content_uploads')->addColumn('variants_required','boolean',['default'=>false]);

        // Exact immutable generation selected by each revision, not a
        // dynamic lookup of whatever binding becomes current later.
        foreach ([
            'symsvel_content_revision_documents'=>'fk_content_revision_gallery_generation',
            'symsvel_content_revision_covers'=>'fk_content_revision_cover_generation',
        ] as $name=>$foreignKey) {
            $relation = $schema->getTable($name);
            $relation->addColumn('generation_id','string',['length'=>32,'notnull'=>false]);
            $relation->addForeignKeyConstraint('symsvel_image_generations',['generation_id'],['id'],['onDelete'=>'RESTRICT'],$foreignKey);
        }
        $table = $schema->createTable('symsvel_content_image_confirmations');
        $table->addColumn('id','string',['length'=>32]);
        $table->addColumn('content_id','string',['length'=>32]);
        $table->addColumn('locale','string',['length'=>20]);
        $table->addColumn('upload_id','string',['length'=>32]);
        $table->addColumn('original_id','string',['length'=>32]);
        $table->addColumn('actor_id','bigint');
        $table->addColumn('image_usage','string',['length'=>16]);
        $table->addColumn('receipt','text',['notnull'=>false]);
        $table->addColumn('expires_at','bigint',['notnull'=>false]);
        $table->addColumn('state','string',['length'=>16]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['upload_id','image_usage'],'uniq_content_image_confirmation_usage');
        $table->addIndex(['state','expires_at'],'idx_content_image_confirmation_expiry');
        $table->addForeignKeyConstraint('symsvel_content_uploads',['content_id','locale','upload_id'],['content_id','locale','id'],['onDelete'=>'RESTRICT'],'fk_content_image_confirmation_owner');
        $table->addForeignKeyConstraint('symsvel_documents',['original_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_image_confirmation_original');

        $binding = $schema->createTable('symsvel_content_image_generations');
        $binding->addColumn('upload_id','string',['length'=>32]);
        $binding->addColumn('image_usage','string',['length'=>16]);
        $binding->addColumn('generation_id','string',['length'=>32]);
        $binding->setPrimaryKey(['upload_id','image_usage']);
        $binding->addUniqueIndex(['generation_id'],'uniq_content_image_generation');
        $binding->addForeignKeyConstraint('symsvel_content_uploads',['upload_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_image_generation_upload');
        $binding->addForeignKeyConstraint('symsvel_image_generations',['generation_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_image_generation_native');

        $deletion = $schema->createTable('symsvel_content_image_deletions');
        $deletion->addColumn('upload_id','string',['length'=>32]);
        $deletion->addColumn('sort_order','integer');
        $deletion->addColumn('document_id','string',['length'=>32]);
        $deletion->setPrimaryKey(['upload_id','sort_order']);
        $deletion->addUniqueIndex(['document_id'],'uniq_content_image_deletion_doc');
        $deletion->addForeignKeyConstraint('symsvel_content_uploads',['upload_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_image_deletion_upload');
        $deletion->addForeignKeyConstraint('symsvel_document_deletions',['document_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_image_deletion_native');

        // Allocate business identity before any native reservation or worker I/O.
        $projection = $schema->createTable('symsvel_content_public_projections');
        $projection->addColumn('id','string',['length'=>32]);
        $projection->addColumn('generation_id','string',['length'=>32]);
        $projection->addColumn('slot','string',['length'=>16]);
        $projection->addColumn('state','string',['length'=>16]);
        $projection->addColumn('ready_id','string',['length'=>32,'notnull'=>false]);
        $projection->addColumn('deletion_id','string',['length'=>32,'notnull'=>false]);
        $projection->setPrimaryKey(['id']);
        $projection->addUniqueIndex(['generation_id','slot'],'uniq_content_public_slot');
        $projection->addIndex(['state','id'],'idx_content_public_state');
        $projection->addForeignKeyConstraint('symsvel_image_generations',['generation_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_public_generation');
        $projection->addForeignKeyConstraint('symsvel_image_public_projections',['ready_id'],['document_id'],['onDelete'=>'RESTRICT'],'fk_content_public_ready');
        $projection->addForeignKeyConstraint('symsvel_document_deletions',['deletion_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_public_deletion');

        $destination = $schema->createTable('symsvel_content_public_destinations');
        $destination->addColumn('projection_id','string',['length'=>32]);
        $destination->addColumn('scope','string',['length'=>8]);
        $destination->addColumn('content_id','string',['length'=>32]);
        $destination->addColumn('locale','string',['length'=>20]);
        $destination->addColumn('revision','integer');
        $destination->addColumn('upload_id','string',['length'=>32]);
        $destination->addColumn('image_usage','string',['length'=>16]);
        $destination->addColumn('slot','string',['length'=>16]);
        $destination->setPrimaryKey(['scope','content_id','locale','upload_id','image_usage','slot']);
        $destination->addIndex(['projection_id'],'idx_content_public_destination_projection');
        $destination->addForeignKeyConstraint('symsvel_content_public_projections',['projection_id'],['id'],['onDelete'=>'RESTRICT'],'fk_content_public_destination');
        $destination->addForeignKeyConstraint('symsvel_content_uploads',['content_id','locale','upload_id'],['content_id','locale','id'],['onDelete'=>'RESTRICT'],'fk_content_public_destination_owner');
        // Revision number is evidence, deliberately not a FK: ordinary
        // editorial pruning must not erase a retained withdrawal obligation.
    }

    public function down(Schema $schema): void
    {
        if ((int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_uploads WHERE preparing_usage IS NOT NULL OR variants_required = ?', [true], [\Doctrine\DBAL\ParameterType::BOOLEAN]) > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_revision_documents WHERE generation_id IS NOT NULL') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_revision_covers WHERE generation_id IS NOT NULL') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_image_confirmations') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_image_generations') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_image_deletions') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_destinations') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections') > 0) {
            $this->throwIrreversibleMigrationException('Unresolved image confirmation intents must be retained.');
        }
        $schema->dropTable('symsvel_content_public_destinations');
        $schema->dropTable('symsvel_content_public_projections');
        $schema->dropTable('symsvel_content_image_deletions');
        $schema->dropTable('symsvel_content_image_generations');
        $schema->dropTable('symsvel_content_image_confirmations');
        foreach ([
            'symsvel_content_revision_documents'=>'fk_content_revision_gallery_generation',
            'symsvel_content_revision_covers'=>'fk_content_revision_cover_generation',
        ] as $name=>$foreignKey) {
            $relation = $schema->getTable($name);
            $relation->removeForeignKey($foreignKey);
            $relation->dropColumn('generation_id');
        }
        $schema->getTable('symsvel_content_uploads')->dropColumn('preparing_usage');
        $schema->getTable('symsvel_content_uploads')->dropColumn('variants_required');
    }
}
