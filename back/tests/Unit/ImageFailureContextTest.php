<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Unit;

use Doctrine\DBAL\Exception as DbalException;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Contents\Controller\ImageFailureContext;
use SymSvel\Module\Documents\DocumentCreationException;
use SymSvel\Module\Documents\DocumentDeletionException;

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

    public function testNativeLifecycleWrappersPreserveOnlyClosedDiagnostics(): void
    {
        foreach ([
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
            'documents.lifecycle.incomplete' => 'document_lifecycle',
            'documents.lifecycle.deletion_incomplete' => 'document_lifecycle',
            'documents.lifecycle.recovery_conflict' => 'document_lifecycle',
            'documents.storage.write_failed /private/file.jpg?token=secret' => 'unknown',
        ] as $message => $reason) {
            $cause = new \RuntimeException($message);
            foreach ([
                $cause,
                new DocumentCreationException('sensitive-id', $cause),
                new DocumentDeletionException('sensitive-id', $cause),
            ] as $error) {
                self::assertSame(['exception_class' => $error::class, 'reason' => $reason, 'platform' => PHP_OS_FAMILY], ImageFailureContext::from($error));
            }
        }
    }

    public function testDatabaseFailureNeverDisclosesSqlOrDocumentIdentity(): void
    {
        $cause = new class('SQL and sensitive parameters') extends \RuntimeException implements DbalException {
        };
        $error = new DocumentCreationException('sensitive-id', $cause);
        self::assertSame(['exception_class' => DocumentCreationException::class, 'reason' => 'document_database', 'platform' => PHP_OS_FAMILY], ImageFailureContext::from($error));
    }

    public function testArbitraryExceptionChainsAreNotInterpreted(): void
    {
        $error = new \RuntimeException('outer error', 0, new \RuntimeException('documents.storage.write_failed'));
        self::assertSame(['exception_class' => \RuntimeException::class, 'reason' => 'unknown', 'platform' => PHP_OS_FAMILY], ImageFailureContext::from($error));
    }
}
