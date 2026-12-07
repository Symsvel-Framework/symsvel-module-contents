<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Declaration;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Contents\Persistence\ContentRepository;

/** Explicit maintenance operation; never deletes, publishes or overwrites editorial data. */
final readonly class DeclaredContentSynchronizer
{
    public function __construct(
        private Connection $connection,
        private ContentRepository $repository,
        private ContentCatalogue $catalogue,
    ) {
    }

    /** Explicit single-definition provisioning, idempotent and non-destructive. */
    public function provision(string $key): ?string
    {
        $definition = $this->catalogue->get($key);
        if ($definition === null) {
            return null;
        }
        return $this->connection->transactional(function () use ($key, $definition): string {
            $existing = $this->repository->findByKey($key);
            if ($existing === null) {
                return $this->repository->create($definition->kind, $key);
            }
            if ($existing['kind'] !== $definition->kind) {
                throw new \DomainException('contents.declaration.kind_conflict');
            }
            return $existing['id'];
        });
    }

    /** @return array<string, string> Declared key => stable content ID. */
    public function synchronize(): array
    {
        return $this->connection->transactional(function (): array {
            $result = [];
            foreach ($this->catalogue->all() as $key => $definition) {
                $existing = $this->repository->findByKey($key);
                if ($existing === null) {
                    $result[$key] = $this->repository->create($definition->kind, $key);
                    continue;
                }
                if ($existing['kind'] !== $definition->kind) {
                    throw new \DomainException('contents.declaration.kind_conflict');
                }
                $result[$key] = $existing['id'];
            }
            return $result;
        });
    }
}
