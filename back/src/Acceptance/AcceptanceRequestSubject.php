<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Acceptance;

use Symfony\Component\HttpFoundation\Request;

/** Resolves only a verified App principal; never reads an actor from client data. */
interface AcceptanceRequestSubject
{
    public function resolve(Request $request): ?AcceptanceSubject;
}
