<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Declaration\ContentDefinition;
use SymSvel\Module\Contents\Declaration\ContentDefinitionProvider;
use SymSvel\Module\Contents\Declaration\DeclaredContentSynchronizer;
use SymSvel\Module\Contents\Persistence\ContentRepository;

final class DeclaredContentSynchronizerTest extends TestCase
{
    private Connection $connection;
    private ContentRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new ContentRepository($this->connection);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
    }

    public function testIdempotentAndNonDestructiveAcrossProviderRemoval(): void
    {
        $definition = new ContentDefinition('project.terms', 'legal', ['app'], 'bo.project.terms');
        $sync = $this->sync([$definition]);
        $ids = $sync->synchronize();
        $id = $ids['project.terms'];
        self::assertSame($ids, $sync->synchronize());
        $this->repository->addLocale($id, 'en', 'terms');
        $this->repository->saveDraft($id, 'en', 0, 'Terms', 'Customized');
        $this->repository->publish($id, 'en', 1, 1);
        self::assertSame([], $this->sync([])->synchronize());
        self::assertSame($ids, $sync->synchronize());
        self::assertSame('Customized', $this->repository->published($id, 'en')['body']);
    }

    public function testKindConflictRollsBackEarlierProvisioning(): void
    {
        $existing = $this->repository->create('page', 'zeta.terms');
        try {
            $this->sync([
                new ContentDefinition('alpha.help', 'page', ['app'], 'bo.alpha.help'),
                new ContentDefinition('zeta.terms', 'legal', ['app'], 'bo.zeta.terms'),
            ])->synchronize();
            self::fail('Expected declaration conflict');
        } catch (\DomainException $e) {
            self::assertSame('contents.declaration.kind_conflict', $e->getMessage());
        }
        self::assertNull($this->repository->findByKey('alpha.help'));
        self::assertSame($existing, $this->repository->findByKey('zeta.terms')['id']);
    }

    private function sync(array $definitions): DeclaredContentSynchronizer
    {
        $provider = new class($definitions) implements ContentDefinitionProvider {
            public function __construct(private array $values) {}
            public function definitions(): iterable { yield from $this->values; }
        };
        return new DeclaredContentSynchronizer($this->connection, $this->repository, new ContentCatalogue([$provider]));
    }
}
