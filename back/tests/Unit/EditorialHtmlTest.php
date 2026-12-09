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

    public function testOversizeRejectedRatherThanTruncated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new EditorialHtml())->sanitize(str_repeat('a', 20001));
    }
}
