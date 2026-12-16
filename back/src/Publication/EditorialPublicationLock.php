<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * @internal Single local publication/visibility writer per trusted volume.
 * All participating mutators MUST use this same lock. No TTL, no lease
 * expiry, no wait queue, no distributed-storage or multi-host guarantee.
 * This lock is distinct from the native image worker admission lock.
 */
final readonly class EditorialPublicationLock
{
    private LockFactory $factory;

    public function __construct(string $storageRoot)
    {
        if ($storageRoot === '' || (!str_starts_with($storageRoot,'/')
            && preg_match('~\A[A-Za-z]:[\\\\/]~',$storageRoot) !== 1)) {
            throw self::unavailable();
        }
        $root = rtrim($storageRoot,'/\\');
        $canonical = realpath($root);
        if ($canonical === false || dirname($canonical) === $canonical || is_link($root) || !is_dir($canonical)) {
            throw self::unavailable();
        }
        $directory = $canonical.DIRECTORY_SEPARATOR.'system';
        clearstatcache(true,$directory);
        $node = @lstat($directory);
        if ($node === false || ($node['mode'] & 0170000) !== 0040000
            || (PHP_OS_FAMILY !== 'Windows' && ($node['mode'] & 0077) !== 0)) {
            throw self::unavailable();
        }
        $this->factory = new LockFactory(new FlockStore($directory));
    }

    /** @template T @param callable():T $work @return T */
    public function run(callable $work): mixed
    {
        $lock = $this->factory->createLock('symsvel-contents-publication',null);
        if (!$lock->acquire()) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('contents.documents.recovery_conflict');
    }
}
