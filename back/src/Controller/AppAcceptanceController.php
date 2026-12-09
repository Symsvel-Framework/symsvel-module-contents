<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Contents\Acceptance\AcceptanceRequestSubject;
use SymSvel\Module\Contents\Acceptance\AcceptanceSubject;
use SymSvel\Module\Contents\Acceptance\ContentAcceptance;

/** Read-only self-service. Acceptance itself remains an explicit business operation. */
final readonly class AppAcceptanceController
{
    public function __construct(
        private ContentAcceptance $acceptances,
        private LoggerInterface $logger,
        private ?AcceptanceRequestSubject $subjects = null,
    ) {}

    #[Route('/api/contents/acceptances', name: 'symsvel_contents_app_acceptances', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->run($request, function (AcceptanceSubject $subject) use ($request): Response {
            $after = $request->query->all()['after'] ?? null;
            if ($after !== null && !is_string($after)) {
                throw new \InvalidArgumentException();
            }
            return self::json(['data'=>$this->acceptances->listEvidence($subject, $after)]);
        });
    }

    #[Route('/api/contents/acceptances/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/{version<\d+>}', name: 'symsvel_contents_app_acceptance', methods: ['GET'])]
    public function show(Request $request, string $id, string $locale, int $version): Response
    {
        return $this->run($request, function (AcceptanceSubject $subject) use ($id, $locale, $version): Response {
            $proof = $this->acceptances->evidence($subject, $id, $locale, $version);
            return $proof === null ? self::failure(404) : self::json(['data'=>$proof]);
        });
    }

    #[Route('/api/contents/acceptances/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/{version<\d+>}/media/{upload<[a-f0-9]{32}>}', name: 'symsvel_contents_app_acceptance_media', methods: ['GET'])]
    public function media(Request $request, string $id, string $locale, int $version, string $upload): Response
    {
        return $this->run($request, function (AcceptanceSubject $subject) use ($id, $locale, $version, $upload): Response {
            $proof = $this->acceptances->evidence($subject, $id, $locale, $version);
            if ($proof === null) return self::failure(404);
            $snapshot = $proof['snapshot'];
            foreach (array_filter([$snapshot['cover'], ...$snapshot['attachments']]) as $media) {
                if ($media['id'] !== $upload) continue;
                $disposition = HeaderUtils::makeDisposition('attachment', $media['originalName'], 'document');
                $stream = $this->acceptances->openMedia($subject, $id, $locale, $version, $upload);
                if ($stream === null) return self::failure(404);
                $response = new StreamedResponse(static function () use ($stream): void {
                    try { fpassthru($stream); } finally { fclose($stream); }
                }, 200, [
                    'Content-Type'=>$media['mimeType'],
                    'Content-Length'=>(string) $media['size'],
                    'Content-Disposition'=>$disposition,
                    'X-Content-Type-Options'=>'nosniff',
                    'Cross-Origin-Resource-Policy'=>'same-origin',
                    'Content-Security-Policy'=>"default-src 'none'; sandbox",
                    'Cache-Control'=>'private, no-store',
                ]);
                return $response;
            }
            return self::failure(404);
        });
    }

    private function run(Request $request, callable $operation): Response
    {
        try {
            $subject = $this->subjects?->resolve($request);
            if ($subject === null) return self::failure(401);
            return $operation($subject);
        } catch (\InvalidArgumentException) {
            return self::failure(400);
        } catch (\RuntimeException | \JsonException $error) {
            $this->logger->warning('contents.acceptance.read_unavailable', ['exception_class'=>$error::class]);
            return self::failure(503);
        }
    }

    private static function failure(int $status): JsonResponse
    {
        return self::json(['error'=>['code'=>match($status) {
            400=>'invalid_request',401=>'unauthorized',404=>'not_found',default=>'unavailable',
        }]], $status);
    }

    private static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control'=>'private, no-store']);
    }
}
