<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

/** Storage is unavailable before the editorial transaction starts. */
final class PublicationLockUnavailable extends \RuntimeException
{
}
