<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Acceptance;

/**
 * Trusted server-side principal, constructed only after authentication or
 * business authorization. Never hydrate this value from an HTTP payload.
 */
final readonly class AcceptanceSubject
{
    public string $key;

    public function __construct(string $context, string $identity)
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $context)
            || $identity === '' || strlen($identity) > 255 || !preg_match('//u', $identity)
            || preg_match('/[\x00-\x1f\x7f]/', $identity)) {
            throw new \InvalidArgumentException('contents.acceptance.invalid');
        }
        // Stable, case-sensitive, namespaced pseudonymous lookup; not anonymization.
        $this->key = hash('sha256', $context."\0".$identity);
    }
}
