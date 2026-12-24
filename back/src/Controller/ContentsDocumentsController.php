<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Contents\Editorial\EditorialDocuments;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Documents\DocumentCreationException;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Languages\Service\LanguageCatalog;

final readonly class ContentsDocumentsController
{
    public function __construct(
        private BoAccessGate $gate,
        private EditorialDocuments $documents,
        private ContentExposure $exposure,
        private DocumentResponseFactory $responses,
        private LanguageCatalog $languages,
        private LoggerInterface $logger,
    ) {}

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/documents', name: 'symsvel_contents_documents_list', methods: ['GET'])]
    public function index(Request $request, string $id, string $locale): Response
    {
        return $this->bo($request, 'list', function () use ($request, $id, $locale): Response {
            $after = $request->query->all()['after'] ?? null;
            if ($after !== null && !is_string($after)) {
                throw new \InvalidArgumentException();
            }
            return self::json(['data'=>$this->documents->available($id,$locale,$after)]);
        });
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/documents', name: 'symsvel_contents_documents_upload', methods: ['POST'])]
    public function upload(Request $request, string $id, string $locale): Response
    {
        return $this->bo($request, 'edit', function () use ($request, $id, $locale): Response {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile || count($request->files->all()) !== 1 || $request->request->all() !== []
                || !$file->isValid() || !in_array($locale, array_column($this->languages->availableForAdministration(),'iso_code'), true)) {
                throw new \InvalidArgumentException();
            }
            $upload = $this->documents->upload($id,$locale,$file);
            $document = $this->documents->ownedDocument($id,$locale,$upload);
            if ($document === null) {
                return self::fail(503);
            }
            return self::json(['data'=>[
                'id'=>$upload,'originalName'=>$document->originalName,'mimeType'=>$document->mimeType,
                'size'=>$document->size,'visibility'=>'private',
            ]],201);
        });
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/documents/{upload<[a-f0-9]{32}>}', name: 'symsvel_contents_documents_purge', methods: ['DELETE'])]
    public function purge(Request $request,string $id,string $locale,string $upload): Response
    {
        return $this->bo($request,'edit',function () use ($request,$id,$locale,$upload): Response {
            if ($request->getContent() !== '' || !in_array($locale,array_column($this->languages->availableForAdministration(),'iso_code'),true)) {
                throw new \InvalidArgumentException();
            }
            if (!$this->documents->purgeImage($id,$locale,$upload)) return self::fail(404);
            return self::json(['data'=>['deleted'=>true]]);
        });
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/documents/{upload<[a-f0-9]{32}>}/{mode<preview|download>}', name: 'symsvel_contents_documents_read', methods: ['GET'])]
    public function read(Request $request,string $id,string $locale,string $upload,string $mode): Response
    {
        return $this->bo($request,'list',function () use ($id,$locale,$upload,$mode): Response {
            $document = $this->documents->ownedDocument($id,$locale,$upload);
            if ($document === null) {
                return self::fail(404);
            }
            return $mode === 'preview' ? $this->responses->privatePreview($document->id) : $this->responses->privateDownload($document->id);
        });
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/id/{id<[a-f0-9]{32}>}/revisions/{revision<\d+>}/documents/{upload<[a-f0-9]{32}>}', name: 'symsvel_contents_documents_public_download', methods: ['GET'])]
    public function published(string $scope,string $locale,string $id,int $revision,string $upload): Response
    {
        // Re-evaluate the exact public revision for each request; an old URL
        // does not retain access after a new publication or visibility change.
        $page = $this->exposure->byId($scope,$locale,$id);
        if ($page === null || $page['revision'] !== $revision
            || !in_array($upload,array_column($page['attachments'],'id'),true)
            || $this->exposure->usesImageGeneration($page,$upload,ImageUsage::Gallery)) {
            return self::fail(404);
        }
        $document = $this->documents->ownedDocument($id,$locale,$upload);
        if ($document === null) {
            return self::fail(404);
        }
        try {
            // Navigation download, not a generic public/CDN URL or inline embed.
            return $this->responses->privateDownload($document->id);
        } catch (\RuntimeException $error) {
            $this->logger->warning('contents.documents.download_unavailable',['upload'=>$upload,'exception_class'=>$error::class]);
            return self::fail(404);
        }
    }

    #[Route('/apiopen/contents/{scope<app|front>}/{locale<[a-z]{2,4}>}/id/{id<[a-f0-9]{32}>}/revisions/{revision<\d+>}/cover/{upload<[a-f0-9]{32}>}', name: 'symsvel_contents_public_cover', methods: ['GET'])]
    public function publishedCover(string $scope,string $locale,string $id,int $revision,string $upload): Response
    {
        $page = $this->exposure->byId($scope,$locale,$id);
        if ($page === null || $page['revision'] !== $revision || ($page['cover']['id'] ?? null) !== $upload
            || $this->exposure->usesImageGeneration($page,$upload,ImageUsage::Cover)) {
            return self::fail(404);
        }
        $document = $this->documents->ownedDocument($id,$locale,$upload);
        if ($document === null || !in_array($document->mimeType,ContentRepository::COVER_TYPES,true)) return self::fail(404);
        try {
            $response = $this->responses->privatePreview($document->id);
            // Only this already-public, exact-revision image may be embedded across origins.
            $response->headers->set('Cross-Origin-Resource-Policy','cross-origin');
            return $response;
        } catch (\RuntimeException $error) {
            $this->logger->warning('contents.documents.cover_unavailable',['upload'=>$upload,'exception_class'=>$error::class]);
            return self::fail(404);
        }
    }

    private function bo(Request $request,string $action,callable $operation): Response
    {
        $decision = $this->gate->check($request,'contents',$action);
        if (!$decision->allowed()) {
            return self::fail($decision->status);
        }
        try {
            return $operation();
        } catch (\InvalidArgumentException) {
            return self::fail(400);
        } catch (\DomainException $error) {
            return self::fail($error->getMessage() === 'contents.locale.not_found' ? 404 : 409);
        } catch (DocumentCreationException $error) {
            $this->logger->warning('contents.documents.upload_incomplete',['document_id'=>$error->documentId]);
            return self::fail(503);
        } catch (\RuntimeException $error) {
            $this->logger->warning('contents.documents.unavailable',['exception_class'=>$error::class]);
            return self::fail(503);
        }
    }

    private static function fail(int $status): JsonResponse
    {
        return self::json(['error'=>['code'=>match($status){
            400=>'invalid_request',401=>'unauthorized',403=>'forbidden',404=>'not_found',409=>'conflict',default=>'unavailable',
        }]],$status);
    }

    private static function json(array $data,int $status=200): JsonResponse
    {
        $response = new JsonResponse($data,$status);
        $response->headers->set('Cache-Control','no-store');
        return $response;
    }
}
