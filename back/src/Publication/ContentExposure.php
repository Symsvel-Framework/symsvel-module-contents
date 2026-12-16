<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Contents\Declaration\ContentCatalogue;
use SymSvel\Module\Contents\Editorial\EditorialHtml;
use SymSvel\Module\Contents\Editorial\FaqItems;
use SymSvel\Module\Contents\Persistence\ContentRepository;
use SymSvel\Module\Languages\Service\LanguageCatalog;

/** Default-deny exposure. Scope is a publication destination, never an identity boundary. */
final readonly class ContentExposure
{
    public function __construct(
        private Connection $connection,
        private ContentRepository $repository,
        private ContentCatalogue $catalogue,
        private LanguageCatalog $languages,
        private EditorialHtml $html,
    ) {}

    public function settings(string $id): array
    {
        $content = $this->repository->find($id);
        if ($content === null) {
            throw new \DomainException('contents.locale.not_found');
        }
        $rows = array_column($this->connection->fetchAllAssociative(
            'SELECT scope, visibility, generation FROM symsvel_content_exposure WHERE content_id = ?', [$id],
        ), null, 'scope');
        $result = [];
        foreach (['app', 'front'] as $scope) {
            $row = $rows[$scope] ?? ['visibility' => 'hidden', 'generation' => 0];
            $result[$scope] = [
                'visibility' => $row['visibility'],
                'generation' => (int) $row['generation'],
                'eligible' => $this->eligible($content, $scope),
            ];
        }
        return $result;
    }

    /** Exact revision membership; a managed image must never use raw public download. */
    public function usesImageGeneration(array $page,string $upload,\SymSvel\Module\Documents\Image\ImageUsage $usage): bool
    {
        return $this->repository->revisionImageGenerationId($page['id'],$page['locale'],$page['revision'],$upload,$usage)!==null;
    }

    /** Menu membership eligibility is not public exposure. Existing links remain valid. */
    public function menuScopes(string $id): array
    {
        // A trashed identity may only lose its existing menu memberships.
        if ($this->repository->isTrashed($id)) return ['app'=>false,'front'=>false];
        $settings = $this->settings($id);
        $entry = $this->repository->structureEntry($id);
        $attached = $entry !== null && $entry['kind'] === 'page' && $entry['parent_id'] !== null;
        return array_map(static fn (array $scope): bool => !$attached && $scope['eligible'] === true, $settings);
    }

    public function change(string $id, string $scope, string $visibility, int $expected): int
    {
        if (!in_array($scope, ['app', 'front'], true)
            || !in_array($visibility, ['hidden', 'public'], true) || $expected < 0 || $expected >= 2147483647) {
            throw new \InvalidArgumentException('contents.exposure.invalid');
        }
        $content = $this->repository->find($id);
        if ($content === null) {
            throw new \DomainException('contents.locale.not_found');
        }
        if ($visibility === 'public' && !$this->eligible($content, $scope)) {
            throw new \DomainException('contents.exposure.conflict');
        }
        $identity = ['content_id' => $id, 'scope' => $scope];
        $next = $expected + 1;
        try {
            if ($expected === 0) {
                $this->connection->insert('symsvel_content_exposure', $identity + ['visibility' => $visibility, 'generation' => $next]);
            } elseif ($this->connection->update('symsvel_content_exposure', [
                'visibility' => $visibility, 'generation' => $next,
            ], $identity + ['generation' => $expected]) !== 1) {
                throw new \DomainException('contents.exposure.conflict');
            }
        } catch (UniqueConstraintViolationException $e) {
            throw new \DomainException('contents.exposure.conflict', 0, $e);
        }
        return $next;
    }

    public function bySlug(string $scope, string $locale, string $slug): ?array
    {
        if (strlen($slug) > 160 || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
            return null;
        }
        return $this->resolve($scope, $locale, 'l.slug', $slug);
    }

    public function byId(string $scope, string $locale, string $id): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            return null;
        }
        return $this->resolve($scope, $locale, 'c.id', $id);
    }

    /** Stable declared identity for module-owned presentation, independent of editorial slug. */
    public function byKey(string $scope, string $locale, string $key): ?array
    {
        if (strlen($key) > 160 || !preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/D', $key)
            || $this->catalogue->get($key) === null) {
            return null;
        }
        return $this->resolve($scope, $locale, 'c.content_key', $key);
    }

    /** Safe menu metadata only. Never return unpublished titles, bodies or owner keys. */
    public function publicLinks(string $scope, string $locale, array $ids): array
    {
        if (!in_array($scope, ['app', 'front'], true)
            || !in_array($locale, array_column($this->languages->publicLanguages(), 'iso_code'), true)
            || $ids === [] || count($ids) > 1000) {
            return [];
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
                throw new \InvalidArgumentException('contents.identity.invalid');
            }
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.kind, c.content_key, l.slug, r.title, r.body, r.faq_items
             FROM symsvel_contents c
             JOIN symsvel_content_exposure e ON e.content_id = c.id
             JOIN symsvel_content_locales l ON l.content_id = c.id
             JOIN symsvel_content_revisions r ON r.content_id = l.content_id AND r.locale = l.locale AND r.revision = l.published_revision
             WHERE NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id) AND e.scope = ? AND e.visibility = ? AND l.locale = ? AND c.id IN (?)',
            [$scope, 'public', $locale, array_values(array_unique($ids))],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING],
        );
        $links = [];
        foreach ($rows as $row) {
            if (!$this->eligible($row, $scope)) {
                continue;
            }
            try {
                $this->html->sanitize($row['body']);
                if ($row['kind'] === 'faq') {
                    FaqItems::decode($row['faq_items']);
                }
            } catch (\InvalidArgumentException | \JsonException) {
                continue;
            }
            $links[$row['id']] = ['title' => $row['title'], 'slug' => $row['slug']];
        }
        return $links;
    }

    /** Navigation is presentation only: it never changes an identity's own exposure. */
    public function navigation(string $scope, string $locale, array $page): array
    {
        $entry = $this->repository->structureEntry($page['id']);
        $parent = $entry['parent_id'] ?? null;
        $links = $parent === null ? [] : $this->publicLinks($scope, $locale, [$parent]);
        return [
            'parent' => isset($links[$parent]) ? ['id'=>$parent, 'kind'=>'section'] + $links[$parent] : null,
            'sections' => $page['kind'] === 'section' ? $this->childPage($scope,$locale,$page['id'],'section',0) : null,
            'articles' => $page['kind'] === 'section' ? $this->childPage($scope,$locale,$page['id'],'page',0) : null,
        ];
    }

    /** Bounded public listing, never the BO draft-title catalogue. */
    public function children(string $scope, string $locale, string $id, string $kind, int $offset): ?array
    {
        if (!in_array($kind,['section','page'],true) || $offset < 0 || $offset > 2147483597) return null;
        $parent = $this->byId($scope,$locale,$id);
        if ($parent === null || $parent['kind'] !== 'section') return null;
        return $this->childPage($scope,$locale,$id,$kind,$offset);
    }

    private function childPage(string $scope,string $locale,string $parent,string $kind,int $offset): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('c.id')->from('symsvel_content_positions','p')
            ->innerJoin('p','symsvel_contents','c','c.id = p.content_id')
            ->innerJoin('c','symsvel_content_exposure','e','e.content_id = c.id')
            ->innerJoin('c','symsvel_content_locales','l','l.content_id = c.id')
            ->innerJoin('l','symsvel_content_revisions','r','r.content_id = l.content_id AND r.locale = l.locale AND r.revision = l.published_revision')
            ->where('NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id) AND p.parent_id = :parent AND c.kind = :kind AND c.content_key IS NULL AND e.scope = :scope AND e.visibility = :visibility AND l.locale = :locale')
            ->setParameters(['parent'=>$parent,'kind'=>$kind,'scope'=>$scope,'visibility'=>'public','locale'=>$locale])
            ->orderBy('p.sort_order','ASC')->addOrderBy('c.id','ASC')
            ->setFirstResult($offset)->setMaxResults(51);
        $ids = $query->executeQuery()->fetchFirstColumn();
        $more = count($ids) > 50;
        $ids = array_slice($ids,0,50);
        // Reuse the exact-locale published link contract, including HTML safety checks.
        $links = $this->publicLinks($scope,$locale,$ids);
        $items = [];
        foreach ($ids as $id) {
            if (isset($links[$id])) $items[] = ['id'=>$id,'kind'=>$kind] + $links[$id];
        }
        return ['items'=>$items,'next'=>$more && $offset <= 2147483547 ? $offset+50 : null];
    }

    private function resolve(string $scope, string $locale, string $column, string $value): ?array
    {
        if (!in_array($scope, ['app', 'front'], true)
            || !in_array($locale, array_column($this->languages->publicLanguages(), 'iso_code'), true)) {
            return null;
        }
        // Scope exposure and the published revision must be read in one SQL snapshot.
        $row = $this->connection->fetchAssociative(
            'SELECT c.id, c.kind, c.content_key, c.revision AS revision_mode, v.version_number, l.slug, r.revision, r.title, r.body, r.seo_title, r.seo_description, r.faq_items
             FROM symsvel_contents c
             JOIN symsvel_content_exposure e ON e.content_id = c.id
             JOIN symsvel_content_locales l ON l.content_id = c.id
             JOIN symsvel_content_revisions r ON r.content_id = l.content_id AND r.locale = l.locale AND r.revision = l.published_revision
             LEFT JOIN symsvel_content_official_versions v ON v.content_id = r.content_id AND v.locale = r.locale AND v.revision = r.revision
             WHERE NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id) AND e.scope = ? AND e.visibility = ? AND l.locale = ? AND '.$column.' = ?',
            [$scope, 'public', $locale, $value],
        );
        if ($row === false || !$this->eligible($row, $scope)) {
            return null;
        }
        try {
            $body = $this->html->sanitize($row['body']);
            $faq = $row['kind'] === 'faq' ? FaqItems::decode($row['faq_items']) : null;
        } catch (\InvalidArgumentException | \JsonException) {
            return null;
        }
        return [
            'id' => $row['id'], 'kind' => $row['kind'], 'locale' => $locale, 'slug' => $row['slug'],
            'revision' => (int) $row['revision'],
            'versioning' => in_array($row['revision_mode'], [true, 1, '1', 't', 'true'], true),
            'official_version' => $row['version_number'] === null ? null : (int) $row['version_number'],
            'title' => $row['title'], 'body' => $body,
            'seo_title' => $row['seo_title'], 'seo_description' => $row['seo_description'], 'faq_items' => $faq,
            'attachments' => $this->repository->attachments($row['id'], $locale, (int) $row['revision']),
            'cover' => $this->repository->cover($row['id'], $locale, (int) $row['revision']),
        ];
    }

    private function eligible(array $content, string $scope): bool
    {
        if ($content['content_key'] === null) {
            return true;
        }
        $definition = $this->catalogue->get($content['content_key']);
        return $definition !== null && $definition->kind === $content['kind'] && in_array($scope, $definition->scopes, true);
    }
}
