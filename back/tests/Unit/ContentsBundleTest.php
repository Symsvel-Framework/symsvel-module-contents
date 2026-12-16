<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\ContentsBundle;

final class ContentsBundleTest extends TestCase
{
    public function testEvidenceTablesAreDeclaredAndManagedByMigrations(): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 3).'/module.json'), true, 16, JSON_THROW_ON_ERROR);
        foreach (['tables', 'manualTables'] as $key) {
            self::assertContains('symsvel_content_official_versions', $manifest[$key]);
            self::assertContains('symsvel_content_acceptances', $manifest[$key]);
            self::assertContains('symsvel_content_image_confirmations', $manifest[$key]);
            self::assertContains('symsvel_content_image_generations', $manifest[$key]);
            self::assertContains('symsvel_content_image_deletions', $manifest[$key]);
        }
    }

    public function testBundleCanBeInstantiated(): void
    {
        self::assertInstanceOf(ContentsBundle::class, new ContentsBundle());
    }
}
