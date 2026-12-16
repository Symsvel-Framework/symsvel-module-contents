<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Permission\ContentsPermissionProvider;

final class CatalogueTranslationTest extends TestCase
{
    public function testAllScopeCataloguesHaveMatchingNonEmptyLeafKeys(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['bo', 'app', 'front'] as $scope) {
            $catalogues = [];
            foreach (['fr', 'en'] as $locale) {
                $source = file_get_contents($root.'/'.$scope.'/src/lib/translations/'.$locale.'.ts');
                self::assertIsString($source);
                $catalogues[$locale] = self::leaves(json_decode(substr(trim($source), 15, -10), true, 16, JSON_THROW_ON_ERROR));
            }
            self::assertSame(array_keys($catalogues['fr']), array_keys($catalogues['en']), $scope);
            if ($scope === 'bo') {
                foreach (['faqQuestion','faqAnswer','faqAdd','faqRemove','faqUp','faqDown','faqHint','faqLegacy','unpublish','confirmUnpublish','unpublishHint'] as $key) {
                    self::assertArrayHasKey($key, $catalogues['en']);
                }
            }
        }
    }

    private static function leaves(array $values, string $prefix = ''): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $path = $prefix.$key;
            if (is_array($value)) {
                $result += self::leaves($value, $path.'.');
                continue;
            }
            self::assertIsString($value, $path);
            self::assertNotSame('', trim($value), $path);
            $result[$path] = $value;
        }
        ksort($result, SORT_STRING);
        return $result;
    }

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
            foreach (['invalid_request', 'unauthorized', 'forbidden', 'not_found', 'conflict', 'unavailable', 'committed_write_incomplete'] as $error) {
                self::assertNotEmpty($catalogue['errors'][$error]);
            }
        }
        self::assertSame(array_keys($catalogues[0]['errors']), array_keys($catalogues[1]['errors']));
    }
}
