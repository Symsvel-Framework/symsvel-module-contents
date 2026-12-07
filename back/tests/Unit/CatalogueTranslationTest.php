<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Permission\ContentsPermissionProvider;

final class CatalogueTranslationTest extends TestCase
{
    public function testEveryPermissionAndApiErrorHasBothTranslations(): void
    {
        $root = dirname(__DIR__, 3).'/bo/src/lib/translations/';
        $catalogues = [];
        foreach (['fr', 'en'] as $locale) {
            $text = file_get_contents($root.$locale.'.ts');
            self::assertMatchesRegularExpression('/\Aexport default \{[\s\S]+\} as const;\s*\z/', $text);
            $catalogues[] = json_decode(substr(trim($text), 15, -10), true, 16, JSON_THROW_ON_ERROR);
        }
        foreach ($catalogues as $catalogue) {
            foreach ((new ContentsPermissionProvider())->permissions() as $permission) {
                self::assertNotEmpty($catalogue['permissions'][$permission->action]);
                self::assertSame('bo.contents.permissions.'.$permission->action, $permission->label);
            }
            foreach (['invalid_request', 'unauthorized', 'forbidden', 'not_found', 'conflict', 'unavailable'] as $error) {
                self::assertNotEmpty($catalogue['errors'][$error]);
            }
        }
        self::assertSame(array_keys($catalogues[0]['errors']), array_keys($catalogues[1]['errors']));
    }
}
