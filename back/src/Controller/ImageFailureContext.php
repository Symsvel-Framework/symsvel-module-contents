<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

/** @internal Closed diagnostic vocabulary. Never log exception messages or upload data. */
final class ImageFailureContext
{
    /** @return array{exception_class:string, reason:string, platform:string} */
    public static function from(\Throwable $error): array
    {
        $reason = match ($error->getMessage()) {
            'documents.upload.image_worker_limits_unavailable' => 'worker_limits',
            'documents.upload.image_worker_failed' => 'worker_failed',
            'documents.upload.image_worker_timeout' => 'worker_timeout',
            'documents.upload.invalid_image_policy' => 'image_policy',
            default => 'unknown',
        };

        return ['exception_class' => $error::class, 'reason' => $reason, 'platform' => PHP_OS_FAMILY];
    }
}
