<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use SymSvel\Module\Contents\Controller\BoContentsController;
use SymSvel\Module\Contents\Acceptance\ContentAcceptance;
use SymSvel\Module\Contents\Controller\ContentsDocumentsController;
use SymSvel\Module\Contents\Controller\PublicContentsController;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Permission\ContentsPermissionProvider;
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
        $builder->register(ContentAcceptance::class)->setAutowired(true);
        $builder->register(EditorialHtml::class);
        $builder->register(EditorialDocuments::class)->setAutowired(true);
        $builder->register(ContentsDocumentsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentExposure::class)->setAutowired(true);
        $builder->register(PublicContentsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentsPermissionProvider::class)->addTag('symsvel.acls.permission_provider');
        $builder->register(BoContentsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentCatalogue::class)
            ->setArgument(0, new TaggedIteratorArgument('symsvel.contents.definition_provider'));
        $builder->register(DeclaredContentSynchronizer::class)->setAutowired(true);
    }
}
