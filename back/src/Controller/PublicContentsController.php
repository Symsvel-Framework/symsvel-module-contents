<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Publication\EditorialPublicImages;

final readonly class PublicContentsController
{
    public function __construct(private ContentExposure $exposure,private ?EditorialPublicImages $images=null) {}

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/pages/{slug<[a-z0-9-]+>}', name: 'symsvel_contents_public_slug', methods: ['GET'], format: 'json')]
    public function page(string $scope, string $locale, string $slug): JsonResponse
    {
        $page = $this->exposure->bySlug($scope, $locale, $slug);
        if ($page !== null) $page['navigation'] = $this->exposure->navigation($scope,$locale,$page);
        return $this->reply($this->withImages($scope,$page));
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/id/{id<[a-f0-9]{32}>}', name: 'symsvel_contents_public_id', methods: ['GET'], format: 'json')]
    public function identity(string $scope, string $locale, string $id): JsonResponse
    {
        return $this->reply($this->withImages($scope,$this->exposure->byId($scope, $locale, $id)));
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/key/{key<[a-z][a-z0-9_.-]*>}', name: 'symsvel_contents_public_key', methods: ['GET'], format: 'json')]
    public function declared(string $scope, string $locale, string $key): JsonResponse
    {
        return $this->reply($this->withImages($scope,$this->exposure->byKey($scope, $locale, $key)));
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/id/{id<[a-f0-9]{32}>}/children/{kind<section|page>}', name: 'symsvel_contents_public_children', methods: ['GET'], format: 'json')]
    public function children(Request $request,string $scope,string $locale,string $id,string $kind): JsonResponse
    {
        $offset = $request->query->all()['offset'] ?? '0';
        if (!is_string($offset) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D',$offset) || (int)$offset > 2147483597) {
            $response = new JsonResponse(['error'=>['code'=>'invalid_request']],400);
            $response->headers->set('Cache-Control','no-store');
            return $response;
        }
        return $this->reply($this->exposure->children($scope,$locale,$id,$kind,(int)$offset));
    }

    private function withImages(string $scope,?array $page): ?array
    {
        return $page===null || $this->images===null ? $page : $this->images->present($scope,$page);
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
