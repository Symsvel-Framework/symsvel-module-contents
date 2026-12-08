<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Editorial\FaqItems;

final class FaqItemsTest extends TestCase
{
    public function testOrderedQuestionsAndSafeText(): void
    {
        $items = FaqItems::normalize([
            ['question'=>'  <A>  ', 'answer'=>"one\r\ntwo & three"],
            ['question'=>'B', 'answer'=>'second'],
        ]);
        self::assertSame(['<A>','B'],array_column($items,'question'));
        self::assertSame('<h2>&lt;A&gt;</h2><p>one<br>two &amp; three</p><h2>B</h2><p>second</p>',FaqItems::html($items));
        self::assertSame($items,FaqItems::decode(json_encode($items,JSON_THROW_ON_ERROR)));
        self::assertNull(FaqItems::decode(null));
    }

    #[DataProvider('invalid')]
    public function testRejectInvalid(array $items): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FaqItems::normalize($items);
    }

    public static function invalid(): iterable
    {
        yield [[]];
        yield [[['question'=>'','answer'=>'x']]];
        yield [[['question'=>'x','answer'=>' ']]];
        yield [[['question'=>'x','answer'=>'y','extra'=>1]]];
        yield [[['question'=>"bad\nquestion",'answer'=>'y']]];
        yield [[['question'=>'x','answer'=>str_repeat('x',8001)]]];
        yield [array_fill(0,100,['question'=>'x','answer'=>str_repeat('&',100)])];
    }
}
