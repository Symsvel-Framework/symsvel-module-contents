<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Publication\PublicationState;

final class PublicationStateTest extends TestCase
{
    public function testDraftDoesNotChangePublicRevision(): void
    {
        $published = (new PublicationState())->withDraft(1)->publish(1);
        $draft = $published->withDraft(2);

        self::assertSame(1, $draft->publishedRevision);
        self::assertSame(2, $draft->draftRevision);
        self::assertNull($published->draftRevision);

        $next = $draft->publish(2);
        self::assertSame(2, $next->publishedRevision);
        self::assertNull($next->draftRevision);
        self::assertSame(1, $draft->publishedRevision);
    }

    public function testWithdrawalRetainsWorkingDraftOrPreviousPublication(): void
    {
        $state = new PublicationState(1, 3);
        $withdrawn = $state->unpublish(1);
        self::assertNull($withdrawn->publishedRevision);
        self::assertSame(3, $withdrawn->draftRevision);
        self::assertSame(1, $state->publishedRevision);
        self::assertSame(1, (new PublicationState(1))->unpublish(1)->draftRevision);
        self::assertSame(3, $withdrawn->publish(3)->publishedRevision);
    }

    public function testCannotWithdrawStalePublication(): void
    {
        $this->expectException(\DomainException::class);
        (new PublicationState(3))->unpublish(1);
    }

    public function testCannotPublishAStaleDraft(): void
    {
        $state = (new PublicationState(1))->withDraft(2)->withDraft(3);

        $this->expectException(\DomainException::class);
        $state->publish(2);
    }

    public function testCannotPublishWithoutDraft(): void
    {
        $this->expectException(\DomainException::class);
        (new PublicationState(1))->publish(1);
    }

    public function testCannotEditPublishedRevisionInPlace(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PublicationState(1))->withDraft(1);
    }

    public function testRejectsNonPositiveRevision(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PublicationState(null, 0);
    }
}
