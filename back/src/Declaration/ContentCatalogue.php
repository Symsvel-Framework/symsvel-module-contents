<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Declaration;

final readonly class ContentCatalogue
{
    /** @var array<string, ContentDefinition> */
    private array $definitions;

    /** @param iterable<ContentDefinitionProvider> $providers */
    public function __construct(iterable $providers)
    {
        $definitions = [];
        foreach ($providers as $provider) {
            if (!$provider instanceof ContentDefinitionProvider) {
                throw new \LogicException('Invalid content definition provider.');
            }
            foreach ($provider->definitions() as $definition) {
                if (!$definition instanceof ContentDefinition || isset($definitions[$definition->key])) {
                    throw new \LogicException('Invalid or duplicate content definition.');
                }
                $definitions[$definition->key] = $definition;
                if (count($definitions) > 1000) {
                    throw new \LogicException('Content catalogue exceeds supported size.');
                }
            }
        }
        ksort($definitions, SORT_STRING);
        $this->definitions = $definitions;
    }

    /** @return array<string, ContentDefinition> */
    public function all(): array
    {
        return $this->definitions;
    }

    public function get(string $key): ?ContentDefinition
    {
        return $this->definitions[$key] ?? null;
    }
}
