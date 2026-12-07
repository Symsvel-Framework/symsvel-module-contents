<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Contents\Publication\ContentExposure;

final readonly class PublicContentsController
{
    public function __construct(private ContentExposure $exposure) {}

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/pages/{slug<[a-z0-9-]+>}', name: 'symsvel_contents_public_slug', methods: ['GET'], format: 'json')]
    public function page(string $scope, string $locale, string $slug): JsonResponse
    {
        return $this->reply($this->exposure->bySlug($scope, $locale, $slug));
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/id/{id<[a-f0-9]{32}>}', name: 'symsvel_contents_public_id', methods: ['GET'], format: 'json')]
    public function identity(string $scope, string $locale, string $id): JsonResponse
    {
        return $this->reply($this->exposure->byId($scope, $locale, $id));
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/key/{key<[a-z][a-z0-9_.-]*>}', name: 'symsvel_contents_public_key', methods: ['GET'], format: 'json')]
    public function declared(string $scope, string $locale, string $key): JsonResponse
    {
        return $this->reply($this->exposure->byKey($scope, $locale, $key));
    }

    private function reply(?array $data): JsonResponse
    {
        $response = $data === null
            ? new JsonResponse(['error' => ['code' => 'not_found']], 404)
            : new JsonResponse(['data' => $data]);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
