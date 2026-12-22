<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Controller\ImageFailureContext;

final class ImageFailureContextTest extends TestCase
{
    public function testOnlyCanonicalDiagnosticsLeaveTheException(): void
    {
        foreach ([
            'image_worker_limits_unavailable' => 'worker_limits',
            'image_worker_failed' => 'worker_failed',
            'image_worker_timeout' => 'worker_timeout',
            'invalid_image_policy' => 'image_policy',
            'image_worker_failed /private/file.jpg?token=secret' => 'unknown',
        ] as $message => $reason) {
            $error = new \RuntimeException('documents.upload.'.$message);
            self::assertSame(['exception_class' => \RuntimeException::class, 'reason' => $reason, 'platform' => PHP_OS_FAMILY], ImageFailureContext::from($error));
        }
    }
}
