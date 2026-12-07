<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\ContentsBundle;

final class ContentsBundleTest extends TestCase
{
    public function testBundleCanBeInstantiated(): void
    {
        self::assertInstanceOf(ContentsBundle::class, new ContentsBundle());
    }
}
