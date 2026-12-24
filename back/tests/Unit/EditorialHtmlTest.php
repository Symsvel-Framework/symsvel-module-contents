<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Editorial\EditorialHtml;

final class EditorialHtmlTest extends TestCase
{
    public function testSafeMarkupAndIdempotence(): void
    {
        $html = new EditorialHtml();
        $result = $html->sanitize('<p>Bonjour <strong>Monde</strong> <a href="https://example.com">lien</a></p>');
        self::assertStringContainsString('<strong>Monde</strong>', $result);
        self::assertStringContainsString('https://example.com', $result);
        self::assertSame($result, $html->sanitize($result));
    }

    public function testActiveMarkupAndUnsafeLinksAreRemoved(): void
    {
        $result = (new EditorialHtml())->sanitize('<p onclick="alert(1)" style="color:red">Text</p><script>alert(1)</script><iframe src="https://example.com"></iframe><svg onload="alert(1)"></svg><a href="jav&#x61;script:alert(1)">bad</a><img src=x onerror=alert(1)>');
        foreach (['onclick', 'style=', '<script', '<iframe', '<svg', '<img', 'javascript:', 'onerror'] as $needle) {
            self::assertStringNotContainsString($needle, strtolower($result));
        }
        self::assertStringContainsString('Text', $result);
    }

    public function testSafePresentationIsCanonicalAndIdempotent(): void
    {
        $html = new EditorialHtml();
        $result = $html->sanitize('<p class="editorial-lead editorial-lead"><span style="background-color:#FFEEAA; color:#123ABC;" class="editorial-accent">Bonjour</span></p>');
        self::assertStringContainsString('class="editorial-lead"', $result);
        self::assertStringContainsString('class="editorial-accent"', $result);
        self::assertStringContainsString('style="color: #123abc; background-color: #ffeeaa"', $result);
        self::assertSame($result, $html->sanitize($result));
    }

    public function testPresentationRejectsUnsupportedCssAndClassNames(): void
    {
        $html = new EditorialHtml();
        foreach ([
            'color:red',
            'color:#123456; position:fixed',
            'background-color:url(https://example.test/x)',
            'color:var(--bo-text)',
            'color:#123456!important',
            'color:#123456;color:#654321',
            'color:expression(alert(1))',
            'color:#123456; background-image:url(javascript:alert(1))',
        ] as $css) {
            $result = $html->sanitize('<span style="'.$css.'">Text</span>');
            self::assertStringNotContainsString('style=', $result);
            self::assertStringContainsString('Text', $result);
        }
        foreach (['bo-shell', 'editorial-lead hidden', 'editorial-', 'editorial-FOO', 'editorial-x:bad'] as $class) {
            self::assertStringNotContainsString('class=', $html->sanitize('<p class="'.$class.'">Text</p>'));
        }
        $result = $html->sanitize('<p style="color:#123456"><span id="x" onclick="alert(1)">Text</span></p><style>body{display:none}</style><link rel="stylesheet" href="https://example.test/style.css">');
        foreach (['style=', 'id=', 'onclick=', '<style', '<link'] as $needle) {
            self::assertStringNotContainsString($needle, $result);
        }
    }

    public function testOversizeRejectedRatherThanTruncated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new EditorialHtml())->sanitize(str_repeat('a', 20001));
    }
}
