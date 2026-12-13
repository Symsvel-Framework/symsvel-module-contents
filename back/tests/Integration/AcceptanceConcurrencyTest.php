<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Persistence\ContentRepository;

final class AcceptanceConcurrencyTest extends TestCase
{
    private Connection $connection;
    private string $root;
    private array $workers = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-acceptance-race-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->connection = DatabaseFixture::connect($this->root.'/database.sqlite');
        DatabaseFixture::migrate($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        foreach ($this->workers as [$process, $pipes]) {
            if (is_resource($process)) {
                if (proc_get_status($process)['running']) proc_terminate($process, 9);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
        }
        if (isset($this->connection)) DatabaseFixture::close($this->connection);
        if (isset($this->root) && is_dir($this->root)) {
            foreach (glob($this->root.'/*') ?: [] as $file) if (is_file($file)) unlink($file);
            rmdir($this->root);
        }
    }

    public function testConcurrentAcceptanceWaitsForPublicationAndNeverDuplicatesProof(): void
    {
        $r = new ContentRepository($this->connection);
        $id = $r->create('legal');
        $r->addLocale($id, 'fr', 'terms');
        $r->setRevisionMode($id, true, 0);
        $r->saveAndPublish($id, 'fr', 0, 'First', '<p>First</p>');

        // A separate process attempts acceptance while a new version is
        // published but still uncommitted. It must see the committed version,
        // not create a proof of the stale text.
        $this->connection->beginTransaction();
        $r->saveAndPublish($id, 'fr', 2, 'Second', '<p>Second</p>');
        $stale = $this->spawn($id, 1);
        $this->assertWaiting($stale);
        $this->connection->commit();
        self::assertSame(['status'=>'conflict','code'=>'contents.acceptance.conflict'], $this->readWorkerResult($stale));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_acceptances'));

        // Two independent acceptances for the same holder/version queue behind
        // the same locale lock, then must return the same immutable proof.
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?', [$id,'fr']);
        $first = $this->spawn($id, 2);
        $second = $this->spawn($id, 2);
        $this->assertWaiting($first);
        $this->assertWaiting($second);
        $this->connection->commit();
        $a = $this->readWorkerResult($first);
        $b = $this->readWorkerResult($second);
        self::assertSame('accepted', $a['status']);
        self::assertSame($a, $b);
        self::assertSame(2, $a['proof']['version_number']);
        self::assertSame('<p>Second</p>', $a['proof']['snapshot']['body']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_acceptances'));
        self::assertSame(4, $r->state($id,'fr')['generation']);

        // Disabling in another transaction also serializes with acceptance.
        $this->connection->beginTransaction();
        $r->setRevisionMode($id, false, $r->revisionMode($id)['revision_generation'], true);
        $disabled = $this->spawn($id, 2);
        $this->assertWaiting($disabled);
        $this->connection->commit();
        self::assertSame(['status'=>'conflict','code'=>'contents.acceptance.conflict'], $this->readWorkerResult($disabled));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_acceptances'));
    }


    public function testConcurrentPublicationsCannotOverwriteTheWinner(): void
    {
        $sqlite = $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform;
        if ($sqlite) {
            // WAL permits the second connection to read the old committed
            // generation while the first writer still holds its transaction.
            self::assertSame('wal', strtolower((string) $this->connection->fetchOne('PRAGMA journal_mode = WAL')));
        }
        $r = new ContentRepository($this->connection);
        foreach ([false, true] as $versioned) {
            foreach (['publish', 'saveAndPublish'] as $operation) {
                $id = $r->create('legal');
                $r->addLocale($id, 'fr', 'race-'.bin2hex(random_bytes(6)));
                if ($versioned) {
                    $r->setRevisionMode($id, true, 0);
                }
                $r->saveAndPublish($id, 'fr', 0, 'Initial', '<p>Initial</p>');
                $draft = $operation === 'publish' ? $r->saveDraft($id, 'fr', 2, 'Winner', '<p>Winner</p>') : null;
                $expected = $draft ?? 2;
                $request = ['operation'=>$operation, 'generation'=>$expected, 'draft'=>$draft];

                $this->connection->beginTransaction();
                $generation = $operation === 'publish'
                    ? $r->publish($id, 'fr', $expected, $draft)
                    : $r->saveAndPublish($id, 'fr', $expected, 'Winner', '<p>Winner</p>');
                $loser = $this->spawn($id, 0, $request);

                if ($sqlite) {
                    // SQLite cannot upgrade a stale read snapshot to a writer.
                    // The lock error is not a successful publication. After the
                    // winner commits, the same request must fail the CAS.
                    self::assertSame(['status'=>'sqlite_busy'], $this->readWorkerResult($loser));
                    $this->connection->commit();
                    $loser = $this->spawn($id, 0, $request);
                } else {
                    $this->assertWaiting($loser);
                    $this->connection->commit();
                }
                $result = $this->readWorkerResult($loser);
                if (!$sqlite && $result === ['status'=>'deadlock']) {
                    // InnoDB may abort the losing transaction rather than return
                    // a zero-row CAS. A fresh request must still be rejected.
                    $result = $this->readWorkerResult($this->spawn($id, 0, $request));
                }
                self::assertSame(['status'=>'conflict','code'=>'contents.revision.conflict'], $result);
                $state = $r->state($id, 'fr');
                self::assertSame(4, $generation);
                self::assertSame($generation, $state['generation']);
                self::assertNull($state['state']->draftRevision);
                self::assertSame(3, $state['state']->publishedRevision);
                self::assertSame('Winner', $r->published($id, 'fr')['title']);
                self::assertSame('<p>Winner</p>', $r->published($id, 'fr')['body']);
                self::assertSame('Initial', $r->revision($id, 'fr', 1)['title']);
                self::assertCount(2, $r->history($id, 'fr'));
                $official = $r->officialVersions($id, 'fr');
                self::assertSame($versioned ? [2, 1] : [], array_column($official, 'version_number'));
                self::assertSame($versioned ? [3, 1] : [], array_column($official, 'revision'));
                self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_acceptances WHERE content_id = ?', [$id]));
            }
        }
    }

    private function spawn(string $id, int $version, array $request = []): int
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__).'/Fixtures/acceptance-worker.php'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
        self::assertIsResource($process);
        $this->workers[] = [$process,$pipes];
        $index = array_key_last($this->workers);
        fwrite($pipes[0], json_encode(['connection'=>$this->connection->getParams(),'root'=>$this->root,'id'=>$id,'version'=>$version] + $request, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 15);
        self::assertSame("ready\n", fgets($pipes[1]), 'Acceptance worker did not initialize.');
        return $index;
    }

    private function assertWaiting(int $index): void
    {
        $read = [$this->workers[$index][1][1]];
        $write = $except = null;
        self::assertSame(0, stream_select($read,$write,$except,0,200000), 'Worker completed while the parent held the write lock.');
    }

    private function readWorkerResult(int $index): array
    {
        $line = fgets($this->workers[$index][1][1]);
        self::assertIsString($line, 'Acceptance worker did not return a result.');
        return json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    }
}
