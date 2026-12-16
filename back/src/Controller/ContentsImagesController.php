<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Contents\Editorial\EditorialImageImports;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerRejected;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use SymSvel\Module\Languages\Service\LanguageCatalog;

final readonly class ContentsImagesController
{
    public function __construct(
        private BoAccessGate $gate,
        private EditorialImageImports $imports,
        private LanguageCatalog $languages,
        private DocumentErrorTranslator $errors,
        private LoggerInterface $logger,
    ) {}

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/images/{usage<gallery|cover>}',name:'symsvel_contents_image_upload',methods:['POST'])]
    public function upload(Request $request,string $id,string $locale,string $usage): JsonResponse
    {
        return $this->authorized($request,$locale,$usage,function (int $actor,ImageUsage $role) use ($request,$id,$locale): array {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile || !$file->isValid()
                || count($request->files->all()) !== 1 || $request->request->all() !== []) {
                throw new \InvalidArgumentException();
            }
            return $this->imports->upload($actor,$id,$locale,$file,$role);
        },201);
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/images/{upload<[a-f0-9]{32}>}/{usage<gallery|cover>}',name:'symsvel_contents_image_prepare',methods:['POST'])]
    public function prepare(Request $request,string $id,string $locale,string $upload,string $usage): JsonResponse
    {
        return $this->authorized($request,$locale,$usage,function (int $actor,ImageUsage $role) use ($request,$id,$locale,$upload): array {
            if ($request->getContent() !== '' || $request->files->all() !== [] || $request->request->all() !== []) throw new \InvalidArgumentException();
            return $this->imports->prepare($actor,$id,$locale,$upload,$role);
        });
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/images/{upload<[a-f0-9]{32}>}/{usage<gallery|cover>}/{intent<[a-f0-9]{32}>}/confirm',name:'symsvel_contents_image_confirm',methods:['POST'])]
    public function confirm(Request $request,string $id,string $locale,string $upload,string $usage,string $intent): JsonResponse
    {
        return $this->authorized($request,$locale,$usage,function (int $actor,ImageUsage $role) use ($request,$id,$locale,$upload,$intent): array {
            if (strtolower(trim(explode(';',$request->headers->get('Content-Type',''),2)[0])) !== 'application/json'
                || strlen($request->getContent()) > 128 || $request->files->all() !== []) {
                throw new \InvalidArgumentException();
            }
            $data = json_decode($request->getContent(),true,4,JSON_THROW_ON_ERROR);
            if ($data !== ['confirmed'=>true]) throw new \InvalidArgumentException();
            return $this->imports->confirm($actor,$id,$locale,$upload,$role,$intent);
        });
    }

    #[Route('/apibo/contents/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/images/{upload<[a-f0-9]{32}>}/{usage<gallery|cover>}/{intent<[a-f0-9]{32}>}',name:'symsvel_contents_image_cancel',methods:['DELETE'])]
    public function cancel(Request $request,string $id,string $locale,string $upload,string $usage,string $intent): JsonResponse
    {
        return $this->authorized($request,$locale,$usage,function (int $actor,ImageUsage $role) use ($request,$id,$locale,$upload,$intent): array {
            if ($request->getContent() !== '' || $request->files->all() !== [] || $request->request->all() !== []) throw new \InvalidArgumentException();
            return $this->imports->cancel($actor,$id,$locale,$upload,$role,$intent);
        });
    }

    private function authorized(Request $request,string $locale,string $usage,callable $work,int $readyStatus = 200): JsonResponse
    {
        $decision = $this->gate->check($request,'contents','edit');
        if (!$decision->allowed()) return self::failure($decision->status,$decision->status === 401 ? 'unauthorized' : 'forbidden');
        try {
            $role = ImageUsage::tryFrom($usage);
            if ($role === null || !in_array($locale,array_column($this->languages->availableForAdministration(),'iso_code'),true)) throw new \InvalidArgumentException();
            $data = $work($decision->actorId,$role);
            return self::reply(['data'=>$data],$data['status'] === 'confirmation_required' ? 202 : $readyStatus);
        } catch (ImageWorkerRejected $error) {
            return $this->functional($request,$error,$error->reason);
        } catch (\InvalidArgumentException|\DomainException $error) {
            $reason = ImageWorkerRejection::fromFailure($error);
            if ($reason !== null) return $this->functional($request,$error,$reason);
            if ($error->getMessage() === 'contents.locale.not_found') return self::failure(404,'not_found');
            if ($error->getMessage() === 'contents.documents.recovery_conflict') return self::failure(409,'conflict');
            if ($error instanceof \InvalidArgumentException && $error->getMessage() === '') return self::failure(400,'invalid_request');
            $this->logger->warning('contents.images.unavailable',['exception_class'=>$error::class]);
            return self::failure(503,'unavailable');
        } catch (\JsonException) {
            return self::failure(400,'invalid_request');
        } catch (\Throwable $error) {
            if ($error instanceof \RuntimeException && $error->getMessage() === 'documents.upload.image_processing_busy') {
                return self::failure(409,'image_processing_busy',$this->errors->translate($error,self::uiLocale($request)));
            }
            $this->logger->warning('contents.images.unavailable',['exception_class'=>$error::class]);
            return self::failure(503,'unavailable');
        }
    }

    private function functional(Request $request,\Throwable $error,ImageWorkerRejection $reason): JsonResponse
    {
        $status = $reason === ImageWorkerRejection::PreflightChanged || $reason === ImageWorkerRejection::ConfirmationRequired ? 409 : 422;
        return self::failure($status,substr($reason->value,strlen('documents.upload.')),$this->errors->translate($error,self::uiLocale($request)));
    }

    private static function uiLocale(Request $request): ?string
    {
        $value = $request->query->all()['ui_lang'] ?? null;
        return is_string($value) && preg_match('/\A[a-z]{2,4}(?:-[a-z0-9]{2,8})*\z/D',$value) ? $value : null;
    }

    private static function failure(int $status,string $code,?string $message = null): JsonResponse
    {
        return self::reply(['error'=>['code'=>$code]+($message === null ? [] : ['message'=>$message])],$status);
    }

    private static function reply(array $data,int $status): JsonResponse
    {
        $response = new JsonResponse($data,$status);
        $response->headers->set('Cache-Control','no-store');
        return $response;
    }
}
