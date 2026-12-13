<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Contents\Acceptance\AcceptanceSubject;
use SymSvel\Module\Contents\Acceptance\ContentAcceptance;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// Spawned exclusively by the isolated integration fixture. Parameters arrive
// over a private pipe, not argv, and the worker never creates or drops tables.
$input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$connection = DriverManager::getConnection($input['connection']);
if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
    $connection->executeStatement('PRAGMA foreign_keys = ON');
    $connection->executeStatement('PRAGMA busy_timeout = 10000');
}
$contents = new ContentRepository($connection);
$documents = new DocumentService(new DocumentRepository($connection), new LocalStorageOperator($input['root']), new StorageUrlResolver('https://cdn.example.test'));
$service = new ContentAcceptance($connection, $contents, new EditorialHtml(), $documents);
echo "ready\n";
flush();
try {
    if (($input['operation'] ?? null) === 'publish') {
        $generation = $contents->publish($input['id'], 'fr', $input['generation'], $input['draft']);
        echo json_encode(['status'=>'published','generation'=>$generation], JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    if (($input['operation'] ?? null) === 'saveAndPublish') {
        $generation = $contents->saveAndPublish($input['id'], 'fr', $input['generation'], 'Loser', '<p>Loser</p>');
        echo json_encode(['status'=>'published','generation'=>$generation], JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    $proof = $service->accept(new AcceptanceSubject('app', '42'), $input['id'], 'fr', $input['version'], true);
    echo json_encode(['status'=>'accepted','proof'=>$proof], JSON_THROW_ON_ERROR)."\n";
} catch (\DomainException $error) {
    echo json_encode(['status'=>'conflict','code'=>$error->getMessage()], JSON_THROW_ON_ERROR)."\n";
} catch (\Doctrine\DBAL\Exception\DriverException $error) {
    if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform
        && ($error instanceof \Doctrine\DBAL\Exception\RetryableException
            || in_array((string) $error->getCode(), ['5','517'], true))) {
        echo json_encode(['status'=>'sqlite_busy'], JSON_THROW_ON_ERROR)."\n";
    } elseif ($error instanceof \Doctrine\DBAL\Exception\DeadlockException && isset($input['operation'])) {
        echo json_encode(['status'=>'deadlock'], JSON_THROW_ON_ERROR)."\n";
    } else {
        echo json_encode(['status'=>'error','class'=>$error::class], JSON_THROW_ON_ERROR)."\n";
        exit(1);
    }
} catch (\Throwable $error) {
    echo json_encode(['status'=>'error','class'=>$error::class], JSON_THROW_ON_ERROR)."\n";
    exit(1);
} finally {
    $connection->close();
}
