<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Doctrine\DBAL\Exception as DbalException;
use SymSvel\Module\Documents\DocumentCreationException;
use SymSvel\Module\Documents\DocumentDeletionException;

/** @internal Closed diagnostic vocabulary. Never log exception messages or upload data. */
final class ImageFailureContext
{
    /** @return array{exception_class:string, reason:string, platform:string} */
    public static function from(\Throwable $error): array
    {
        // Documents preserves the original failure behind its durable lifecycle
        // exception. Inspect only that known wrapper, never log its ID or cause.
        $cause = $error instanceof DocumentCreationException || $error instanceof DocumentDeletionException
            ? ($error->getPrevious() ?? $error)
            : $error;

        $reason = match ($cause->getMessage()) {
            'documents.upload.image_worker_limits_unavailable' => 'worker_limits',
            'documents.upload.image_worker_failed' => 'worker_failed',
            'documents.upload.image_worker_timeout' => 'worker_timeout',
            'documents.upload.invalid_image_policy' => 'image_policy',
            'documents.storage.invalid_root' => 'storage_root',
            'documents.storage.write_failed' => 'storage_write',
            'documents.storage.read_failed' => 'storage_read',
            'documents.storage.delete_failed' => 'storage_delete',
            'documents.storage.cleanup_failed' => 'storage_cleanup',
            'documents.storage.unsafe_node' => 'storage_unsafe',
            'documents.storage.already_exists' => 'storage_conflict',
            'documents.storage.not_found' => 'storage_missing',
            'documents.lifecycle.integrity' => 'document_integrity',
            'documents.lifecycle.active_transaction' => 'document_transaction',
            'documents.lifecycle.incomplete', 'documents.lifecycle.deletion_incomplete',
            'documents.lifecycle.recovery_conflict' => 'document_lifecycle',
            default => $cause instanceof DbalException ? 'document_database' : 'unknown',
        };

        return ['exception_class' => $error::class, 'reason' => $reason, 'platform' => PHP_OS_FAMILY];
    }
}
