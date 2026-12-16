<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use SymSvel\Module\Contents\Controller\BoContentsController;
use SymSvel\Module\Contents\Acceptance\ContentAcceptance;
use SymSvel\Module\Contents\Acceptance\AuthAcceptanceSubject;
use SymSvel\Module\Contents\Controller\AppAcceptanceController;
use SymSvel\Module\Auth\Identity\RequestPrincipalResolver;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ContainerInterface;
use SymSvel\Module\Contents\Controller\ContentsDocumentsController;
use SymSvel\Module\Contents\Controller\PublicContentsController;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Publication\EditorialImageDestinations;
use SymSvel\Module\Contents\Publication\EditorialImageProjectionJournal;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use Symfony\Component\DependencyInjection\Definition;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Permission\ContentsPermissionProvider;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use SymSvel\Module\Contents\Editorial\EditorialImageConfirmations;
use SymSvel\Module\Contents\Editorial\EditorialImageImports;
use SymSvel\Module\Contents\Controller\ContentsImagesController;
use SymSvel\Module\Documents\Image\ImageGenerationService;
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
        $appAcceptances = $builder->register(AppAcceptanceController::class)->setAutowired(true)->addTag('controller.service_arguments');
        if (interface_exists(RequestPrincipalResolver::class)) {
            $builder->register(AuthAcceptanceSubject::class)->setAutowired(true)
                ->setArgument('$principals', new Reference(RequestPrincipalResolver::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
            $appAcceptances->setArgument('$subjects', new Reference(AuthAcceptanceSubject::class));
        } else {
            $appAcceptances->setArgument('$subjects', null);
        }
        $builder->register(EditorialHtml::class);
        $builder->register(EditorialDocuments::class)->setAutowired(true);
        $builder->register(EditorialImageConfirmations::class)->setAutowired(true);
        $builder->register(EditorialImageImports::class)->setAutowired(true)
            ->setArgument('$generationService',new ServiceClosureArgument(new Reference(ImageGenerationService::class)));
        $builder->register(ContentsImagesController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentsDocumentsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentExposure::class)->setAutowired(true);
        // Private metadata-only graph for Tooling's read-only maintenance gate.
        // No publisher, recovery worker or mutation participant is activated.
        $builder->register(EditorialImageDestinations::class)->setAutowired(true);
        $builder->register(EditorialImageProjectionJournal::class)->setAutowired(true)
            ->setArgument('$native',(new Definition(ImagePublicProjectionRepository::class))->setAutowired(true));
        $builder->register(PublicContentsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(ContentsPermissionProvider::class)->addTag('symsvel.acls.permission_provider');
        // Explicitly disabled until Languages/Settings and maintenance are
        // coordinated. Qualification exercises the real controller with it.
        $builder->register(BoContentsController::class)->setAutowired(true)
            ->setArgument('$publication',null)->addTag('controller.service_arguments');
        $builder->register(ContentCatalogue::class)
            ->setArgument(0, new TaggedIteratorArgument('symsvel.contents.definition_provider'));
        $builder->register(DeclaredContentSynchronizer::class)->setAutowired(true);
    }
}
