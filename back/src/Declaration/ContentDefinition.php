<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Declaration;

/** A code-owned editorial identity, never an authorization or default legal text. */
final readonly class ContentDefinition
{
    /** @param list<'bo'|'app'|'front'> $scopes */
    public function __construct(
        public string $key,
        public string $kind,
        public array $scopes,
        public string $labelKey,
    ) {
        if (strlen($key) > 160 || !preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/D', $key)
            || !in_array($kind, ['page', 'section', 'faq', 'legal'], true)
            || !array_is_list($scopes) || $scopes === [] || count($scopes) > 3
            || count(array_unique($scopes, SORT_REGULAR)) !== count($scopes)) {
            throw new \InvalidArgumentException('Invalid content definition.');
        }
        foreach ($scopes as $scope) {
            if (!in_array($scope, ['bo', 'app', 'front'], true)) {
                throw new \InvalidArgumentException('Invalid content definition scope.');
            }
        }
        $owner = explode('.', $key, 2)[0];
        if (strlen($labelKey) > 200 || !preg_match('/\Abo\.'.preg_quote($owner, '/').'\.[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*\z/D', $labelKey)) {
            throw new \InvalidArgumentException('Invalid content definition translation key.');
        }
    }
}
