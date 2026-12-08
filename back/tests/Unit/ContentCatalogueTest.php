<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Declaration\ContentDefinition;
use SymSvel\Module\Contents\Declaration\ContentDefinitionProvider;

final class ContentCatalogueTest extends TestCase
{
    public function testCatalogueIsDeterministicAndUsesTranslationKeys(): void
    {
        $terms = new ContentDefinition('project.terms', 'legal', ['app', 'front'], 'bo.project.terms');
        $faq = new ContentDefinition('help.faq', 'faq', ['app'], 'bo.help.faq');
        $catalogue = new ContentCatalogue([self::provider([$terms]), self::provider([$faq])]);
        self::assertSame(['help.faq', 'project.terms'], array_keys($catalogue->all()));
        self::assertSame($terms, $catalogue->get('project.terms'));
        self::assertNull($catalogue->get('missing.page'));
        self::assertSame([], (new ContentCatalogue([]))->all());
    }

    public function testDuplicateDefinitionsFailClosed(): void
    {
        $definition = new ContentDefinition('project.terms', 'legal', ['app'], 'bo.project.terms');
        $this->expectException(\LogicException::class);
        new ContentCatalogue([self::provider([$definition]), self::provider([$definition])]);
    }

    #[DataProvider('invalid')]
    public function testInvalidDefinition(string $key, string $kind, array $scopes, string $label): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContentDefinition($key, $kind, $scopes, $label);
    }

    public static function invalid(): iterable
    {
        yield ['terms', 'legal', ['app'], 'bo.project.terms'];
        yield ['project.terms', 'unknown', ['app'], 'bo.project.terms'];
        yield ['project.terms', 'legal', [], 'bo.project.terms'];
        yield ['project.terms', 'legal', ['app', 'app'], 'bo.project.terms'];
        yield ['project.terms', 'legal', ['api'], 'bo.project.terms'];
        yield ['project.terms', 'legal', ['app'], 'bo.other.terms'];
        yield ['project.terms', 'legal', ['app'], 'Terms of use'];
    }

    private static function provider(array $definitions): ContentDefinitionProvider
    {
        return new class($definitions) implements ContentDefinitionProvider {
            public function __construct(private array $values) {}
            public function definitions(): iterable { yield from $this->values; }
        };
    }
}
