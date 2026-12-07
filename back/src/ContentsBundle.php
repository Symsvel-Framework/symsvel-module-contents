<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Declaration\DeclaredContentSynchronizer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\Contents\Persistence\ContentRepository;

final class ContentsBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(ContentRepository::class)->setAutowired(true);
        $builder->register(ContentCatalogue::class)
            ->setArgument(0, new TaggedIteratorArgument('symsvel.contents.definition_provider'));
        $builder->register(DeclaredContentSynchronizer::class)->setAutowired(true);
    }
}
