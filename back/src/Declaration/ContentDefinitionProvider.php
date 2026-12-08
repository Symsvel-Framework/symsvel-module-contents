<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Declaration;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('symsvel.contents.definition_provider')]
interface ContentDefinitionProvider
{
    /** @return iterable<ContentDefinition> */
    public function definitions(): iterable;
}
