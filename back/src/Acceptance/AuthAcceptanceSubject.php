<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Acceptance;

use Symfony\Component\HttpFoundation\Request;
use SymSvel\Module\Auth\Identity\RequestPrincipalResolver;

/** Optional native Auth adapter, registered only when Auth is available. */
final readonly class AuthAcceptanceSubject implements AcceptanceRequestSubject
{
    public function __construct(private ?RequestPrincipalResolver $principals) {}

    public function resolve(Request $request): ?AcceptanceSubject
    {
        $subject = $this->principals?->resolveRequest($request, 'app', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        return $subject === null || $subject->context !== 'app' ? null : new AcceptanceSubject('app', (string) $subject->id);
    }
}
