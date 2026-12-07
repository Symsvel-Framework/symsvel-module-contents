<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\Contents\Persistence\ContentRepository;

final class ContentsBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(ContentRepository::class)->setAutowired(true);
    }
}
