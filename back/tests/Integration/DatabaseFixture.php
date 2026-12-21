<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261207141000;
use DoctrineMigrations\Version20261207154000;
use DoctrineMigrations\Version20261207170000;
use DoctrineMigrations\Version20261207180000;
use DoctrineMigrations\Version20261208163000;
use DoctrineMigrations\Version20261208190000;
use DoctrineMigrations\Version20261209080000;
use DoctrineMigrations\Version20261209160000;
use DoctrineMigrations\Version20261209180000;
use DoctrineMigrations\Version20261214080000;
use DoctrineMigrations\Version20261214103000;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use DoctrineMigrations\Version20261215070000;
use DoctrineMigrations\Version20261215160000;
use DoctrineMigrations\Version20261216100000;
use DoctrineMigrations\Version20261216110000;
use Psr\Log\NullLogger;

/** Only test-owned SQLite or explicitly dedicated, local CI databases. */
final class DatabaseFixture
{
    /** Reproduce pre-variants rows only in the isolated integration database. */
    public static function legacyImage(
        Connection $db,
        \SymSvel\Module\Contents\Editorial\EditorialDocuments $documents,
        string $content,string $locale,\Symfony\Component\HttpFoundation\File\UploadedFile $file,
    ): string {
        $id = $documents->uploadForImage($content,$locale,$file,\SymSvel\Module\Documents\Image\ImageUsage::Gallery);
        $db->update('symsvel_content_uploads',['preparing_usage'=>null,'variants_required'=>false],['id'=>$id],
            ['variants_required'=>\Doctrine\DBAL\Types\Types::BOOLEAN]);
        return $id;
    }

    /** A file-backed SQLite database is needed only for process-crash tests. */
    public static function connect(?string $sqlitePath = null): Connection
    {
        $engine = getenv('SYMSVEL_CONTENTS_TEST_ENGINE') ?: 'sqlite';
        if ('sqlite' === $engine) {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite'] + (
                null === $sqlitePath ? ['memory' => true] : ['path' => $sqlitePath]
            ));
        } else {
            if ('true' !== getenv('CI') || 'true' !== getenv('GITHUB_ACTIONS')) {
                throw new \RuntimeException('External database fixtures are reserved for isolated GitHub CI.');
            }
            $password = getenv('SYMSVEL_CONTENTS_TEST_PASSWORD');
            if (false === $password || '' === $password) {
                throw new \RuntimeException('Missing dedicated CI database password.');
            }
            $params = match ($engine) {
                'postgres' => ['driver' => 'pdo_pgsql', 'port' => 5432, 'user' => 'symsvel_ci'],
                'mysql' => ['driver' => 'pdo_mysql', 'port' => 3306, 'user' => 'symsvel_ci', 'charset' => 'utf8mb4'],
                'mariadb' => ['driver' => 'pdo_mysql', 'port' => 3307, 'user' => 'symsvel_ci', 'charset' => 'utf8mb4'],
                default => throw new \RuntimeException('Unsupported CI database engine.'),
            };
            $connection = DriverManager::getConnection($params + [
                'host' => '127.0.0.1',
                'dbname' => 'symsvel_contents_ci',
                'password' => $password,
            ]);
        }

        // Never drop or reuse a pre-existing schema.
        if ([] !== $connection->createSchemaManager()->listTableNames()) {
            $connection->close();
            throw new \RuntimeException('The dedicated database fixture must be empty.');
        }
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        return $connection;
    }

    public static function migrate(Connection $connection,bool $sharedMedia = true): void
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261207141000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261207154000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261207170000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261207180000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261208163000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261208190000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261209080000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261209160000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261209180000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261214080000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261214103000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261215160000.php';
        $vendor = dirname(__DIR__, 3).'/vendor/symsvel-framework/module-documents/Migration/';
        require_once $vendor.'Version20261202120000.php';
        require_once $vendor.'Version20261202140000.php';
        require_once $vendor.'Version20261215070000.php';
        $schema = new Schema();
        (new Version20261202120000($connection, new NullLogger()))->up($schema);
        (new Version20261202140000($connection, new NullLogger()))->up($schema);
        (new Version20261215070000($connection, new NullLogger()))->up($schema);
        (new Version20261207141000($connection, new NullLogger()))->up($schema);
        (new Version20261207154000($connection, new NullLogger()))->up($schema);
        (new Version20261207170000($connection, new NullLogger()))->up($schema);
        (new Version20261207180000($connection, new NullLogger()))->up($schema);
        (new Version20261208163000($connection, new NullLogger()))->up($schema);
        (new Version20261208190000($connection, new NullLogger()))->up($schema);
        (new Version20261209080000($connection, new NullLogger()))->up($schema);
        (new Version20261209160000($connection, new NullLogger()))->up($schema);
        (new Version20261209180000($connection, new NullLogger()))->up($schema);
        (new Version20261214080000($connection, new NullLogger()))->up($schema);
        (new Version20261214103000($connection, new NullLogger()))->up($schema);
        (new Version20261215160000($connection, new NullLogger()))->up($schema);
        if ($sharedMedia) {
            require_once dirname(__DIR__, 3).'/Migration/Version20261216100000.php';
            require_once dirname(__DIR__, 3).'/Migration/Version20261216110000.php';
            // Fresh fixture builds the final schema in memory; the upgrade
            // test separately executes the real migration's index DDL.
            $schema->getTable('symsvel_content_uploads')->addUniqueIndex(
                ['content_id','id'],'uniq_content_upload_identity',
            );
            (new Version20261216110000($connection, new NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }
    }

    public static function close(Connection $connection): void
    {
        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $schema = $connection->createSchemaManager();
            foreach (['symsvel_settings','symsvel_languages','symsvel_content_public_destinations', 'symsvel_content_public_projections', 'symsvel_content_image_deletions', 'symsvel_content_image_generations', 'symsvel_content_image_confirmations', 'symsvel_content_acceptances', 'symsvel_content_official_versions', 'symsvel_content_trash', 'symsvel_content_positions', 'symsvel_content_structure', 'symsvel_content_revision_covers', 'symsvel_content_revision_documents', 'symsvel_content_uploads', 'symsvel_content_exposure', 'symsvel_content_revisions', 'symsvel_content_locales', 'symsvel_contents', 'symsvel_image_public_projections', 'symsvel_image_generation_slots', 'symsvel_image_generations', 'symsvel_document_deletions', 'symsvel_documents'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $schema->dropTable($table);
                }
            }
        } finally {
            $connection->close();
        }
    }
}
