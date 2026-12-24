<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Controller;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Declaration\DeclaredContentSynchronizer;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Editorial\FaqItems;
use SymSvel\Module\Contents\Publication\ContentExposure;
use SymSvel\Module\Contents\Publication\EditorialImagePublication;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Languages\Service\LanguageCatalog;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\CommittedWriteIncomplete;

#[Route('/apibo/contents', name: 'symsvel_contents_bo_')]
final readonly class BoContentsController
{
    public function __construct(
        private BoAccessGate $gate,
        private ContentRepository $repository,
        private ContentCatalogue $catalogue,
        private EditorialHtml $html,
        private LanguageCatalog $languages,
        private ContentExposure $exposure,
        // Explicit qualification injection only until all visibility writers
        // and maintenance share the publication lock. Bundle binds null.
        private ?EditorialImagePublication $publication = null,
    ) {}

    #[Route('', name: 'list', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'list', function () use ($request): array {
            $after = $request->query->all()['after'] ?? null;
            if ($after !== null && !is_string($after)) {
                throw new \InvalidArgumentException();
            }
            return $this->repository->listWithTitles($after);
        });
    }

    #[Route('/definitions', name: 'definitions', methods: ['GET'])]
    public function definitions(Request $request): JsonResponse
    {
        return $this->run($request, 'list', function (): array {
            $definitions = [];
            foreach ($this->catalogue->all() as $definition) {
                $existing = $this->repository->findByKey($definition->key);
                $definitions[] = [
                    'key'=>$definition->key,'kind'=>$definition->kind,'scopes'=>$definition->scopes,
                    'labelKey'=>$definition->labelKey,'id'=>$existing['id'] ?? null,
                ];
            }
            return $definitions;
        });
    }

    #[Route('/definitions/{key<[a-z][a-z0-9_.-]*>}/provision', name: 'provision', methods: ['POST'])]
    public function provision(Request $request, string $key, DeclaredContentSynchronizer $synchronizer): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($key, $synchronizer): ?array {
            $id = $synchronizer->provision($key);
            return $id === null ? null : ['id'=>$id];
        });
    }

    #[Route('/languages', name: 'languages', methods: ['GET'])]
    public function languages(Request $request): JsonResponse
    {
        return $this->run($request, 'list', fn () => $this->languages->availableForAdministration());
    }

    #[Route('/context', name: 'context', methods: ['GET'])]
    public function context(Request $request, SettingManager $settings): JsonResponse
    {
        return $this->run($request, 'list', function () use ($request, $settings): array {
            $edit = $this->gate->check($request, 'contents', 'edit');
            return [
                'languages' => $this->languages->availableForAdministration(),
                'multilingual' => $settings->get('languages.multilingual') === '1',
                'canEdit' => $edit->allowed(),
                'managedImages' => $edit->allowed() && $this->publication !== null,
                'canPublish' => $this->gate->check($request, 'contents', 'publish')->allowed(),
                'canEditSource' => $edit->allowed() && $edit->roleCode === 'ROLE_DEV',
            ];
        });
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request): array {
            $body = self::body($request, ['kind'], ['parent_id']);
            if (!is_string($body['kind']) || (isset($body['parent_id']) && !is_string($body['parent_id']))) {
                throw new \InvalidArgumentException();
            }
            // Only code-owned provisioning may create a declared identity.
            return ['id' => $this->repository->create($body['kind'], null, $body['parent_id'] ?? null)];
        }, 201);
    }

    #[Route('/slug-preview', name: 'slug_preview', methods: ['GET'])]
    public function slugPreview(Request $request): JsonResponse
    {
        return $this->run($request,'edit',function () use ($request): array {
            $query=$request->query->all();
            $locale=$query['locale']??null;
            $title=$query['title']??null;
            if (!is_string($locale)||!is_string($title)) throw new \InvalidArgumentException();
            $this->assertEditorialLanguage($locale);
            return ['slug'=>$this->repository->previewSlug($locale,$title)];
        });
    }

    #[Route('/initial-draft', name: 'initial_draft', methods: ['POST'])]
    #[Route('/initial-publish', name: 'initial_publish', defaults: ['directPublish' => true], methods: ['POST'])]
    public function initialDraft(Request $request, bool $directPublish = false): JsonResponse
    {
        $readBody = static fn (): array => self::body($request,['kind','locale','title','body','seo_title','seo_description'],['parent_id','items','revision']);
        return $this->run($request,'edit',function () use ($readBody,$directPublish): array {
            $body = $readBody();
            if (array_key_exists('revision', $body) && !is_bool($body['revision'])) {
                throw new \InvalidArgumentException();
            }
            if (!is_string($body['kind']) || !is_string($body['locale']) || (isset($body['parent_id']) && !is_string($body['parent_id']))) {
                throw new \InvalidArgumentException();
            }
            $primary = null;
            foreach ($this->languages->availableForAdministration() as $language) {
                if ($language['primary']) {$primary=$language['iso_code'];break;}
            }
            // Never save text in a different language if Setup/settings changed
            // while the administrator was writing the first draft.
            if ($primary === null || $primary !== $body['locale']) throw new \DomainException('contents.revision.conflict');
            [$html,$items] = $this->firstDraftBody($body,$body['kind']);
            return $this->repository->createInitialDraft($body['kind'],$body['parent_id']??null,$primary,$body['title'],$html,$body['seo_title'],$body['seo_description'],$items,$directPublish,$body['revision']??false);
        },201,static fn (): ?string => ($directPublish || ($readBody()['revision']??false) === true) ? 'publish' : null);
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/initial-draft', name: 'translation_initial_draft', methods: ['POST'])]
    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/initial-publish', name: 'translation_initial_publish', defaults: ['directPublish' => true], methods: ['POST'])]
    public function translationDraft(Request $request,string $id,string $locale,bool $directPublish = false): JsonResponse
    {
        return $this->run($request,'edit',function () use ($request,$id,$locale,$directPublish): ?array {
            $content=$this->repository->find($id);
            if ($content === null) return null;
            return $this->publicationMutation($id,$locale,$directPublish,function () use ($request,$id,$locale,$directPublish,$content): array {
                $this->assertEditorialLanguage($locale);
                $body=self::body($request,['title','body','seo_title','seo_description'],['items','media_source']);
                [$html,$items]=$this->firstDraftBody($body,$content['kind']);
                $source = $body['media_source'] ?? null;
                if (array_key_exists('media_source',$body) && (!is_array($source) || count($source)!==2
                    || !is_string($source['locale']??null) || !is_int($source['revision']??null) || $source['revision']<1)) {
                    throw new \InvalidArgumentException('contents.documents.invalid');
                }
                $primary = null;
                foreach ($this->languages->availableForAdministration() as $language) {
                    if ($language['primary']) {$primary=$language['iso_code'];break;}
                }
                return $this->repository->createTranslationDraft($id,$locale,$body['title'],$html,$body['seo_title'],$body['seo_description'],$items,$directPublish,$primary,$source);
            });
        },201,$directPublish ? 'publish' : null);
    }

    private function firstDraftBody(array $body,string $kind): array
    {
        foreach (['title','body','seo_title','seo_description'] as $key) {
            if (!is_string($body[$key])) throw new \InvalidArgumentException();
        }
        if ($kind === 'faq') {
            if (!is_array($body['items']??null)) throw new \InvalidArgumentException('contents.faq.invalid');
            $items=FaqItems::normalize($body['items']);
            return [$this->html->sanitize(FaqItems::html($items)),$items];
        }
        if (array_key_exists('items',$body)) throw new \InvalidArgumentException('contents.faq.invalid');
        return [$this->html->sanitize($body['body']),null];
    }

    #[Route('/structure', name: 'structure', methods: ['GET'])]
    public function structure(Request $request): JsonResponse
    {
        return $this->run($request, 'list', function () use ($request): array {
            $query = $request->query->all();
            $kind = $query['kind'] ?? null;
            $parent = $query['parent_id'] ?? null;
            $after = $query['after'] ?? null;
            if (!is_string($kind) || ($parent !== null && !is_string($parent)) || ($after !== null && !is_string($after))) {
                throw new \InvalidArgumentException();
            }
            return $this->repository->structure($kind, $parent, $after);
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/structure', name: 'structure_move', methods: ['PUT'])]
    public function move(Request $request, string $id): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id): array {
            $body = self::body($request, ['parent_id','before','generation']);
            if (!is_int($body['generation']) || ($body['parent_id'] !== null && !is_string($body['parent_id']))
                || ($body['before'] !== null && !is_string($body['before']))) {
                throw new \InvalidArgumentException();
            }
            return ['generation'=>$this->repository->move($id, $body['parent_id'], $body['before'], $body['generation'])];
        });
    }

    #[Route('/trash', name: 'trash', methods: ['GET'])]
    public function trash(Request $request): JsonResponse
    {
        return $this->run($request,'list',function () use ($request):array {
            $after=$request->query->all()['after']??null;
            if ($after!==null && !is_string($after)) throw new \InvalidArgumentException();
            return $this->repository->trash($after);
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/restore-trash', name: 'restore_trash', methods: ['POST'])]
    public function restoreTrash(Request $request,string $id): JsonResponse
    {
        return $this->run($request,'edit',function () use ($request,$id):array {
            $body=self::body($request,['generation']);
            if (!is_int($body['generation'])) throw new \InvalidArgumentException();
            $mutation=fn () => $this->repository->restoreTrash($id,$body['generation']);
            return ['generation'=>$this->publication===null ? $mutation() : $this->publication->mutateTrashBatch($id,$mutation,true)];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/deletion', name: 'deletion_plan', methods: ['GET'])]
    public function deletionPlan(Request $request,string $id): JsonResponse
    {
        return $this->run($request,'list',fn():?array=>$this->repository->deletionPlan($id));
    }

    #[Route('/{id<[a-f0-9]{32}>}', name: 'delete', methods: ['DELETE'])]
    public function delete(Request $request,string $id): JsonResponse
    {
        $edit=$this->gate->check($request,'contents','edit');
        if (!$edit->allowed()) return self::fail($edit->status);
        $publish=$this->gate->check($request,'contents','publish');
        if (!$publish->allowed()) return self::fail($publish->status);
        if ($edit->actorId!==$publish->actorId) return self::fail(403);
        return $this->run($request,'edit',function () use ($request,$id): array {
            $body=self::body($request,['strategy','target','generation']);
            if (!is_string($body['strategy'])||($body['target']!==null&&!is_string($body['target']))||!is_int($body['generation'])) throw new \InvalidArgumentException();
            $mutation=fn () => $this->repository->delete($id,$body['strategy'],$body['target'],$body['generation']);
            return ['generation'=>$this->publication===null ? $mutation() : $this->publication->mutateTrashBatch($id,$mutation)];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}', name: 'detail', methods: ['GET'])]
    public function detail(Request $request, string $id): JsonResponse
    {
        return $this->run($request, 'list', function () use ($id): ?array {
            $content = $this->repository->find($id);
            if ($content === null) {
                return null;
            }
            $locales = $this->repository->locales($id);
            foreach ($locales as &$row) {
                foreach (['generation', 'draft_revision', 'published_revision'] as $key) {
                    $row[$key] = $row[$key] === null ? null : (int) $row[$key];
                }
                $row['official_version'] = $this->repository->currentOfficialVersion($id, $row['locale']);
                $row['has_official_versions'] = $row['official_version'] !== null || $this->repository->hasOfficialVersions($id, $row['locale']);
            }
            unset($row);
            return $content + $this->repository->revisionMode($id) + [
                'parent_id' => $this->repository->structureEntry($id)['parent_id'],
                'breadcrumbs' => $this->repository->breadcrumbs($id),
                'child_counts' => $this->repository->childCounts($id),
                'structure_generation' => $this->repository->structureGeneration(),
                'locales' => $locales, 'exposure' => $this->exposure->settings($id),
            ];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/revision-mode', name: 'revision_mode', methods: ['PUT'])]
    public function revisionMode(Request $request, string $id): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id): array {
            $body = self::body($request, ['revision', 'revision_generation'], ['confirm_disable']);
            if (!is_bool($body['revision']) || !is_int($body['revision_generation'])
                || (array_key_exists('confirm_disable', $body) && !is_bool($body['confirm_disable']))) {
                throw new \InvalidArgumentException();
            }
            $mutation=fn () => $this->repository->setRevisionMode($id, $body['revision'], $body['revision_generation'], $body['confirm_disable'] ?? false);
            return $this->publication===null ? $mutation() : $this->publication->mutateContent($id,$mutation);
        }, 200, 'publish');
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/official-versions', name: 'official_versions', methods: ['GET'])]
    public function officialVersions(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, 'list', function () use ($request, $id, $locale): array {
            $this->repository->state($id, $locale);
            $before = $request->query->get('before');
            if ($before !== null && (!is_string($before) || !ctype_digit($before) || strlen($before) > 10)) {
                throw new \InvalidArgumentException();
            }
            return $this->repository->officialVersions($id, $locale, $before === null ? null : (int) $before);
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/locales', name: 'locale', methods: ['POST'])]
    public function addLocale(Request $request, string $id): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id): ?array {
            if ($this->repository->find($id) === null) {
                return null;
            }
            $body = self::body($request, ['locale', 'slug']);
            if (!is_string($body['locale']) || !is_string($body['slug'])) {
                throw new \InvalidArgumentException();
            }
            $this->assertEditorialLanguage($body['locale']);
            $this->repository->addLocale($id, $body['locale'], $body['slug']);
            return ['generation' => 0];
        }, 201);
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/revisions/{revision<\d+>}', name: 'revision', methods: ['GET'])]
    public function revision(Request $request, string $id, string $locale, int $revision): JsonResponse
    {
        return $this->run($request, 'list', function () use ($id, $locale, $revision): ?array {
            $row = $this->repository->revision($id, $locale, $revision);
            if ($row !== null) {
                // Older/imported content must also be safe when previewed.
                $row['body'] = $this->html->sanitize($row['body']);
                $row['revision'] = (int) $row['revision'];
                $row['faq_items'] = FaqItems::decode($row['faq_items']);
                $row['attachments'] = $this->repository->attachments($id, $locale, $revision);
                $row['cover'] = $this->repository->cover($id, $locale, $revision);
                $row['cover_id'] = $this->repository->coverId($id, $locale, $revision);
                unset($row['image_metadata']);
            }
            return $row;
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/draft', name: 'draft', methods: ['PUT'])]
    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/publish-draft', name: 'publish_draft', defaults: ['directPublish' => true], methods: ['PUT'])]
    public function draft(Request $request, string $id, string $locale, bool $directPublish = false): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id, $locale, $directPublish): array {
            if (($this->repository->find($id)['kind'] ?? null) === 'faq') {
                throw new \InvalidArgumentException('contents.faq.invalid');
            }
            $body = self::body($request, ['generation', 'title', 'body', 'seo_title', 'seo_description'], ['attachments','cover_id','image_metadata']);
            if (!is_int($body['generation'])) {
                throw new \InvalidArgumentException();
            }
            foreach (['title', 'body', 'seo_title', 'seo_description'] as $key) {
                if (!is_string($body[$key])) {
                    throw new \InvalidArgumentException();
                }
            }
            $generation = $this->publicationMutation($id,$locale,$directPublish,function () use ($id,$locale,$body,$directPublish): int {
                $this->assertEditorialLanguage($locale);
                $operation = $directPublish ? 'saveAndPublish' : 'saveDraft';
                return $this->repository->{$operation}(
                    $id, $locale, $body['generation'], $body['title'], $this->html->sanitize($body['body']), $body['seo_title'], $body['seo_description'], null, self::attachments($body), self::cover($body), self::imageMetadata($body),
                );
            });
            return $directPublish
                ? ['generation' => $generation, 'draft_revision' => null, 'published_revision' => $generation - 1]
                : ['generation' => $generation, 'draft_revision' => $generation];
        }, 200, $directPublish ? 'publish' : null);
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/faq-draft', name: 'faq_draft', methods: ['PUT'])]
    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/publish-faq-draft', name: 'publish_faq_draft', defaults: ['directPublish' => true], methods: ['PUT'])]
    public function faqDraft(Request $request, string $id, string $locale, bool $directPublish = false): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id, $locale, $directPublish): ?array {
            $content = $this->repository->find($id);
            if ($content === null) {
                return null;
            }
            if ($content['kind'] !== 'faq') {
                throw new \InvalidArgumentException('contents.faq.invalid');
            }
            $body = self::body($request, ['generation', 'title', 'items', 'seo_title', 'seo_description'], ['attachments','cover_id','image_metadata']);
            if (!is_int($body['generation']) || !is_array($body['items'])) {
                throw new \InvalidArgumentException('contents.faq.invalid');
            }
            foreach (['title', 'seo_title', 'seo_description'] as $field) {
                if (!is_string($body[$field])) {
                    throw new \InvalidArgumentException('contents.faq.invalid');
                }
            }
            $generation = $this->publicationMutation($id,$locale,$directPublish,function () use ($id,$locale,$body,$directPublish): int {
                $this->assertEditorialLanguage($locale);
                $items = FaqItems::normalize($body['items']);
                $operation = $directPublish ? 'saveAndPublish' : 'saveDraft';
                return $this->repository->{$operation}(
                    $id, $locale, $body['generation'], $body['title'], $this->html->sanitize(FaqItems::html($items)),
                    $body['seo_title'], $body['seo_description'], $items, self::attachments($body), self::cover($body), self::imageMetadata($body),
                );
            });
            return $directPublish
                ? ['generation' => $generation, 'draft_revision' => null, 'published_revision' => $generation - 1]
                : ['generation' => $generation, 'draft_revision' => $generation];
        }, 200, $directPublish ? 'publish' : null);
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/publish', name: 'publish', methods: ['POST'])]
    public function publish(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, 'publish', function () use ($request, $id, $locale): array {
            $body = self::body($request, ['generation', 'draft_revision']);
            if (!is_int($body['generation']) || !is_int($body['draft_revision'])) {
                throw new \InvalidArgumentException();
            }
            $generation=$this->publicationMutation($id,$locale,true,function () use ($id,$locale,$body): int {
                $this->assertEditorialLanguage($locale);
                $row = $this->repository->revision($id, $locale, $body['draft_revision']);
                if ($row === null || $this->html->sanitize($row['body']) !== $row['body']) {
                    // Never promote historical unsafe markup; it must be saved as a new draft.
                    throw new \DomainException('contents.revision.conflict');
                }
                return $this->repository->publish($id, $locale, $body['generation'], $body['draft_revision']);
            });
            return ['generation'=>$generation];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/unpublish', name: 'unpublish', methods: ['POST'])]
    public function unpublish(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, 'publish', function () use ($request, $id, $locale): array {
            $body = self::body($request, ['generation', 'published_revision']);
            if (!is_int($body['generation']) || !is_int($body['published_revision']) || $body['published_revision'] < 1) {
                throw new \InvalidArgumentException();
            }
            // Withdrawal must remain possible for an inactive language.
            return ['generation'=>$this->publicationMutation($id,$locale,true,
                fn () => $this->repository->unpublish($id, $locale, $body['generation'], $body['published_revision']))];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/exposure/{scope<app|front>}', name: 'exposure', methods: ['PUT'])]
    public function exposure(Request $request, string $id, string $scope): JsonResponse
    {
        return $this->run($request, 'publish', function () use ($request, $id, $scope): array {
            $body = self::body($request, ['generation', 'visibility']);
            if (!is_int($body['generation']) || !is_string($body['visibility'])) {
                throw new \InvalidArgumentException();
            }
            $mutation=fn () => $this->exposure->change($id, $scope, $body['visibility'], $body['generation']);
            return ['generation'=>$this->publication===null ? $mutation() : $this->publication->mutateContent($id,$mutation)];
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/history', name: 'history', methods: ['GET'])]
    public function history(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, 'list', function () use ($request, $id, $locale): array {
            $before = $request->query->all()['before'] ?? null;
            if ($before !== null && (!is_string($before) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $before) || (int) $before > 2147483647)) {
                throw new \InvalidArgumentException('contents.revision.invalid');
            }
            return $this->repository->history($id, $locale, $before === null ? null : (int) $before);
        });
    }

    #[Route('/{id<[a-f0-9]{32}>}/{locale<[a-z]{2,4}(?:-[a-z0-9]{2,8})*>}/restore', name: 'restore', methods: ['POST'])]
    public function restore(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, 'edit', function () use ($request, $id, $locale): ?array {
            $body = self::body($request, ['generation', 'revision']);
            if (!is_int($body['generation']) || !is_int($body['revision'])) {
                throw new \InvalidArgumentException();
            }
            $this->assertEditorialLanguage($locale);
            $row = $this->repository->revision($id, $locale, $body['revision']);
            if ($row === null) {
                return null;
            }
            $items = FaqItems::decode($row['faq_items']);
            $generation = $this->repository->saveDraft(
                $id, $locale, $body['generation'], $row['title'],
                $this->html->sanitize($items === null ? $row['body'] : FaqItems::html($items)), $row['seo_title'], $row['seo_description'], $items,
                $this->repository->attachmentIds($id, $locale, $body['revision']),
                $this->repository->coverId($id, $locale, $body['revision']),
                $this->repository->imageMetadata($id, $locale, $body['revision']),
            );
            return ['generation' => $generation, 'draft_revision' => $generation];
        });
    }

    /**
     * Existing routes retain their authorization and CAS contracts. Draft-only
     * writes do not affect public destinations. Direct publication must perform
     * the language check and metadata write inside the shared lock.
     */
    private function publicationMutation(string $id,string $locale,bool $publishing,callable $mutation): mixed
    {
        if (!$publishing || $this->publication===null) return $mutation();
        return $this->publication->mutateAndSynchronize($id,$locale,$mutation);
    }

    private function assertEditorialLanguage(string $locale): void
    {
        if (!in_array($locale, array_column($this->languages->availableForAdministration(), 'iso_code'), true)) {
            throw new \InvalidArgumentException('contents.locale.invalid');
        }
    }

    private function run(Request $request, string $action, callable $operation, int $status = 200, string|\Closure|null $alsoAction = null): JsonResponse
    {
        $decision = $this->gate->check($request, 'contents', $action);
        if (!$decision->allowed()) {
            return self::fail($decision->status);
        }
        try {
            $requiredAction = $alsoAction instanceof \Closure ? $alsoAction() : $alsoAction;
            if ($requiredAction !== null) {
                $also = $this->gate->check($request, 'contents', $requiredAction);
                if (!$also->allowed()) {
                    return self::fail($also->status);
                }
                if ($decision->actorId !== $also->actorId) {
                    return self::fail(403);
                }
            }
            $data = $operation();
            return $data === null ? self::fail(404) : self::reply(['data' => $data], $status);
        } catch (\SymSvel\Module\Contents\Publication\PublicationLockUnavailable) {
            return self::fail(503);
        } catch (CommittedWriteIncomplete) {
            return self::reply(['error'=>['code'=>CommittedWriteIncomplete::CODE]],503);
        } catch (\InvalidArgumentException | \JsonException) {
            return self::fail(400);
        } catch (UniqueConstraintViolationException) {
            return self::fail(409);
        } catch (RetryableException $e) {
            // A rolled-back write can lose a database lock race before the CAS
            // returns zero. Require a reload; never replay an editorial write.
            if (!in_array($action, ['edit', 'publish'], true)) {
                throw $e;
            }
            return self::fail(409);
        } catch (\DomainException $e) {
            return self::fail($e->getMessage() === 'contents.locale.not_found' ? 404 : 409);
        }
    }

    private static function body(Request $request, array $keys, array $optional = []): array
    {
        if (strtolower(trim(explode(';', $request->headers->get('Content-Type', ''))[0])) !== 'application/json'
            || strlen($request->getContent()) > 150000) {
            throw new \InvalidArgumentException();
        }
        $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data) || array_diff($keys, array_keys($data)) !== [] || array_diff(array_keys($data), [...$keys, ...$optional]) !== []) {
            throw new \InvalidArgumentException();
        }
        return $data;
    }

    private static function cover(array $body): string|false|null
    {
        if (!array_key_exists('cover_id', $body)) return false;
        if ($body['cover_id'] !== null && !is_string($body['cover_id'])) throw new \InvalidArgumentException('contents.documents.invalid');
        return $body['cover_id'];
    }

    private static function imageMetadata(array $body): ?array
    {
        if (!array_key_exists('image_metadata', $body)) return null;
        if (!is_array($body['image_metadata']) || !array_is_list($body['image_metadata'])) throw new \InvalidArgumentException('contents.documents.invalid');
        return $body['image_metadata'];
    }

    private static function attachments(array $body): ?array
    {
        if (!array_key_exists('attachments', $body)) {
            return null;
        }
        if (!is_array($body['attachments']) || !array_is_list($body['attachments'])) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        return $body['attachments'];
    }

    private static function fail(int $status): JsonResponse
    {
        return self::reply(['error' => ['code' => match ($status) {
            400 => 'invalid_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found',
            409 => 'conflict', default => 'unavailable',
        }]], $status);
    }

    private static function reply(array $data, int $status): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
