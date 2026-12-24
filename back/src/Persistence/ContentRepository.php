<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\String\Slugger\AsciiSlugger;
use SymSvel\Module\Contents\Publication\PublicationState;
use SymSvel\Module\Contents\Editorial\FaqItems;
use SymSvel\Module\Contents\Editorial\ImageMetadata;

/** @internal Persistence only. Does not grant access or sanitize editorial markup. */
final class ContentRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function create(string $kind, ?string $key = null, ?string $parent = null): string
    {
        if (!in_array($kind, ['page', 'section', 'faq', 'legal'], true)
            || ($key !== null && (strlen($key) > 160 || !preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/D', $key)))) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        $id = bin2hex(random_bytes(16));
        if ($key !== null) {
            if ($parent !== null) throw new \InvalidArgumentException('contents.structure.invalid');
            // Module-owned identities are deliberately outside the editable hierarchy.
            $this->connection->insert('symsvel_contents', ['id' => $id, 'kind' => $kind, 'content_key' => $key]);
            return $id;
        }

        return $this->connection->transactional(function () use ($id, $kind, $parent): string {
            $this->reserveStructure($this->structureGeneration());
            $this->assertParent($kind, $parent, $id);
            $siblings = $this->siblings($kind, $parent);
            $this->connection->insert('symsvel_contents', [
                'id' => $id, 'kind' => $kind, 'content_key' => null,
            ]);
            $this->writePositions([...$siblings, $id], $parent);
            return $id;
        });
    }


    /** Independent of editorial revision and publication generations. Missing state is generation zero. */
    public function structureGeneration(): int
    {
        $generation = $this->connection->fetchOne('SELECT generation FROM symsvel_content_structure WHERE id = 1');
        return $generation === false ? 0 : (int) $generation;
    }

    private function reserveStructure(int $expected): int
    {
        $next = self::next($expected);
        if ($expected === 0) {
            try {
                $this->connection->insert('symsvel_content_structure', ['id'=>1, 'generation'=>$next]);
            } catch (UniqueConstraintViolationException $e) {
                throw new \DomainException('contents.structure.conflict', 0, $e);
            }
        } elseif ($this->connection->update('symsvel_content_structure', ['generation'=>$next], ['id'=>1, 'generation'=>$expected]) !== 1) {
            throw new \DomainException('contents.structure.conflict');
        }
        return $next;
    }

    /** @return array{id:string,kind:string,content_key:?string,parent_id:?string,sort_order:int}|null */
    public function structureEntry(string $id): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) throw new \InvalidArgumentException('contents.identity.invalid');
        $row = $this->connection->fetchAssociative(
            'SELECT c.id, c.kind, c.content_key, p.parent_id, COALESCE(p.sort_order, 0) AS sort_order
             FROM symsvel_contents c LEFT JOIN symsvel_content_positions p ON p.content_id = c.id
             WHERE c.id = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id)', [$id],
        );
        if ($row === false) return null;
        $row['sort_order'] = (int) $row['sort_order'];
        return $row;
    }

    private function assertParent(string $kind, ?string $parent, string $source): void
    {
        if ($parent === null) return;
        if (!in_array($kind, ['section', 'page'], true)) throw new \InvalidArgumentException('contents.structure.invalid');
        $visited = [$source => true];
        while ($parent !== null) {
            if (isset($visited[$parent])) throw new \InvalidArgumentException('contents.structure.invalid');
            $visited[$parent] = true;
            $entry = $this->structureEntry($parent);
            if ($entry === null || $entry['kind'] !== 'section' || $entry['content_key'] !== null) {
                throw new \InvalidArgumentException('contents.structure.invalid');
            }
            $parent = $entry['parent_id'];
        }
    }

    private function siblingQuery(string $kind, ?string $parent): \Doctrine\DBAL\Query\QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->from('symsvel_contents', 'c')
            ->leftJoin('c', 'symsvel_content_positions', 'p', 'p.content_id = c.id')
            ->where('c.kind = :kind AND c.content_key IS NULL AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = c.id)')->setParameter('kind', $kind)
            ->orderBy('COALESCE(p.sort_order, 0)', 'ASC')->addOrderBy('c.id', 'ASC');
        if ($parent === null) $query->andWhere('p.parent_id IS NULL');
        else $query->andWhere('p.parent_id = :parent')->setParameter('parent', $parent);
        return $query;
    }

    /** @return list<string> */
    private function siblings(string $kind, ?string $parent): array
    {
        return $this->siblingQuery($kind, $parent)->select('c.id')->executeQuery()->fetchFirstColumn();
    }

    private function writePositions(array $ids, ?string $parent): void
    {
        foreach ($ids as $position => $id) {
            $values = ['parent_id'=>$parent, 'sort_order'=>$position];
            // Existing pre-migration identities are implicit roots until first ordered.
            // Writes are serialized by the structure generation; do not infer existence
            // from UPDATE row counts (MySQL may report zero for unchanged values).
            if ($this->connection->fetchOne('SELECT content_id FROM symsvel_content_positions WHERE content_id = ?', [$id]) === false) {
                $this->connection->insert('symsvel_content_positions', ['content_id'=>$id] + $values);
            } else {
                $this->connection->update('symsvel_content_positions', $values, ['content_id'=>$id]);
            }
        }
    }

    /** A move affects the whole section branch. It never writes locales, revisions, exposure or menu memberships. */
    public function move(string $id, ?string $parent, ?string $before, int $expected): int
    {
        return $this->connection->transactional(function () use ($id, $parent, $before, $expected): int {
            $next = $this->reserveStructure($expected);
            $entry = $this->structureEntry($id);
            if ($entry === null) throw new \DomainException('contents.locale.not_found');
            if ($entry['content_key'] !== null || !in_array($entry['kind'], ['section','page'], true)) {
                throw new \InvalidArgumentException('contents.structure.invalid');
            }
            $kind = $entry['kind'];
            $this->assertParent($kind, $parent, $id);
            $oldParent = $entry['parent_id'];
            $siblings = array_values(array_filter($this->siblings($kind, $parent), static fn (string $s): bool => $s !== $id));
            $position = $before === null ? count($siblings) : array_search($before, $siblings, true);
            if ($position === false) throw new \InvalidArgumentException('contents.structure.invalid');
            array_splice($siblings, $position, 0, [$id]);
            $this->writePositions($siblings, $parent);
            if ($oldParent !== $parent) $this->writePositions($this->siblings($kind, $oldParent), $oldParent);
            return $next;
        });
    }

    /** Bounded preview metadata, protected by the same structure CAS as moves. */
    public function deletionPlan(string $id): ?array
    {
        $generation=$this->structureGeneration();
        $entry=$this->structureEntry($id);
        if ($entry===null) return null;
        if ($entry['content_key']!==null) throw new \InvalidArgumentException('contents.structure.invalid');
        $branch=$this->deletionBranch($id,$entry['kind']);
        if ($generation!==$this->structureGeneration()) throw new \DomainException('contents.structure.conflict');
        return ['generation'=>$generation,'sections'=>count(array_filter($branch,static fn(string $kind):bool=>$kind==='section'))-($entry['kind']==='section'?1:0),
            'articles'=>count(array_filter($branch,static fn(string $kind):bool=>$kind==='page'))-($entry['kind']==='page'?1:0)];
    }

    /** @return array<string,string> All active identities, parent before descendants. */
    private function deletionBranch(string $id,string $kind): array
    {
        $branch=[$id=>$kind];
        $queue=$kind==='section'?[$id]:[];
        for ($index=0;$index<count($queue);++$index) {
            $parent=$queue[$index];
            foreach (['section','page'] as $childKind) {
                foreach ($this->siblings($childKind,$parent) as $child) {
                    if (isset($branch[$child])) throw new \DomainException('contents.structure.conflict');
                    $branch[$child]=$childKind;
                    if ($childKind==='section') $queue[]=$child;
                }
            }
        }
        return $branch;
    }

    /** Remove a free identity, either keeping its children or trashing the whole branch. */
    public function delete(string $id,string $strategy,?string $target,int $expected): int
    {
        if (!in_array($strategy,['trash','move'],true)||($strategy==='trash'&&$target!==null)) throw new \InvalidArgumentException('contents.structure.invalid');
        return $this->connection->transactional(function () use ($id,$strategy,$target,$expected): int {
            $next=$this->reserveStructure($expected);
            $entry=$this->structureEntry($id);
            if ($entry===null) throw new \DomainException('contents.locale.not_found');
            if ($entry['content_key']!==null) throw new \InvalidArgumentException('contents.structure.invalid');
            $branch=$this->deletionBranch($id,$entry['kind']);
            if ($strategy==='move') {
                if ($entry['kind']!=='section') throw new \InvalidArgumentException('contents.structure.invalid');
                $this->assertParent('section',$target,$id);
                foreach (['section','page'] as $kind) {
                    $destination=array_values(array_filter($this->siblings($kind,$target),static fn(string $item):bool=>$item!==$id));
                    $this->writePositions([...$destination,...$this->siblings($kind,$id)],$target);
                }
                $branch=[$id=>$entry['kind']];
            }
            $date=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
            foreach ($branch as $item=>$kind) {
                $this->connection->insert('symsvel_content_trash',['content_id'=>$item,'batch_id'=>$id,'deleted_at'=>$date],['deleted_at'=>Types::DATETIME_IMMUTABLE]);
                // Withdraw public pointers and invalidate outstanding revision/exposure CAS.
                // Keep all revisions, uploads and slugs, even if a migration is rolled back.
                $this->connection->executeStatement(
                    'UPDATE symsvel_content_locales SET generation = generation + 1, draft_revision = COALESCE(draft_revision,published_revision), published_revision = NULL WHERE content_id = ?',[$item]);
                $this->connection->executeStatement(
                    'UPDATE symsvel_content_exposure SET generation = generation + 1, visibility = ? WHERE content_id = ?',['hidden',$item]);
            }
            $this->writePositions($this->siblings($entry['kind'],$entry['parent_id']),$entry['parent_id']);
            return $next;
        });
    }

    public function isTrashed(string $id): bool
    {
        return $this->connection->fetchOne('SELECT content_id FROM symsvel_content_trash WHERE content_id = ?',[$id])!==false;
    }

    /** Separate read-only trash inventory. No revision or private file access. */
    public function trash(?string $after=null): array
    {
        if ($after!==null && !preg_match('/\A[0-9a-f]{32}\z/D',$after)) throw new \InvalidArgumentException('contents.identity.invalid');
        $generation=$this->structureGeneration();
        $query=$this->connection->createQueryBuilder()
            ->select('c.id','c.kind','c.content_key','t.batch_id','t.deleted_at')
            ->from('symsvel_content_trash','t')->innerJoin('t','symsvel_contents','c','c.id = t.content_id')
            ->orderBy('c.id','ASC')->setMaxResults(101);
        if ($after!==null) $query->where('c.id > :after')->setParameter('after',$after);
        $rows=$query->executeQuery()->fetchAllAssociative();
        $more=count($rows)>100;
        $rows=$this->withTitles(array_slice($rows,0,100));
        if ($generation!==$this->structureGeneration()) throw new \DomainException('contents.structure.conflict');
        return ['generation'=>$generation,'items'=>$rows,'next'=>$more?$rows[count($rows)-1]['id']:null];
    }

    /** Restore one deletion batch as drafts, without restoring public exposure. */
    public function restoreTrash(string $id,int $expected): int
    {
        return $this->connection->transactional(function () use ($id,$expected): int {
            $next=$this->reserveStructure($expected);
            $row=$this->connection->fetchAssociative(
                'SELECT c.kind,c.content_key,p.parent_id FROM symsvel_content_trash t JOIN symsvel_contents c ON c.id=t.content_id
                 LEFT JOIN symsvel_content_positions p ON p.content_id=c.id WHERE t.content_id=? AND t.batch_id=?',[$id,$id]);
            if ($row===false) throw new \DomainException('contents.locale.not_found');
            if ($row['content_key']!==null) throw new \InvalidArgumentException('contents.structure.invalid');
            $parent=$row['parent_id'];
            if ($parent!==null && $this->structureEntry($parent)===null) $parent=null;
            $this->assertParent($row['kind'],$parent,$id);
            $this->connection->delete('symsvel_content_trash',['batch_id'=>$id]);
            $siblings=array_values(array_filter($this->siblings($row['kind'],$parent),static fn(string $item):bool=>$item!==$id));
            $this->writePositions([...$siblings,$id],$parent);
            return $next;
        });
    }

    /** Exact direct active child counts, independent of list pagination and locale. */
    public function childCounts(string $id): array
    {
        $entry=$this->structureEntry($id);
        $counts=['section'=>0,'page'=>0];
        if ($entry===null || $entry['kind']!=='section' || $entry['content_key']!==null) return $counts;
        $rows=$this->connection->fetchAllAssociative(
            'SELECT c.kind, COUNT(*) AS total FROM symsvel_content_positions p
             JOIN symsvel_contents c ON c.id=p.content_id
             WHERE p.parent_id=? AND c.kind IN (?,?) AND c.content_key IS NULL
             AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id=c.id)
             GROUP BY c.kind',[$id,'section','page']);
        foreach ($rows as $row) $counts[$row['kind']]=(int)$row['total'];
        return $counts;
    }

    /** Read one sibling collection with keyset pagination. Declared identities retain their dedicated catalogue. */
    public function structure(string $kind, ?string $parent, ?string $after = null): array
    {
        if (!in_array($kind, ['section','page','faq','legal'], true)) throw new \InvalidArgumentException('contents.structure.invalid');
        $this->assertParent($kind, $parent, '');
        $generation = $this->structureGeneration();
        $query = $this->siblingQuery($kind, $parent)->select('c.id','c.kind','c.content_key','p.parent_id','COALESCE(p.sort_order, 0) AS sort_order')->setMaxResults(101);
        if ($after !== null) {
            $cursor = $this->structureEntry($after);
            if ($cursor === null || $cursor['content_key'] !== null || $cursor['kind'] !== $kind || $cursor['parent_id'] !== $parent) {
                throw new \InvalidArgumentException('contents.structure.invalid');
            }
            $query->andWhere('(COALESCE(p.sort_order, 0) > :position OR (COALESCE(p.sort_order, 0) = :position AND c.id > :after))')
                ->setParameter('position', $cursor['sort_order'])->setParameter('after', $after);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 100;
        $rows = array_slice($rows, 0, 100);
        foreach ($rows as &$row) $row['sort_order'] = (int) $row['sort_order'];
        unset($row);
        $rows = $this->withTitles($rows);
        if ($generation !== $this->structureGeneration()) throw new \DomainException('contents.structure.conflict');
        return ['generation'=>$generation, 'items'=>$rows, 'next'=>$more ? $rows[count($rows)-1]['id'] : null];
    }

    /** Ordered ancestors, from root to immediate parent; never returns editorial bodies. */
    public function breadcrumbs(string $id): ?array
    {
        $entry = $this->structureEntry($id);
        if ($entry === null) return null;
        $seen = [$id=>true];
        $rows = [];
        while ($entry['parent_id'] !== null) {
            $parent = $entry['parent_id'];
            if (isset($seen[$parent])) throw new \DomainException('contents.structure.conflict');
            $seen[$parent] = true;
            $entry = $this->structureEntry($parent);
            if ($entry === null || $entry['kind'] !== 'section' || $entry['content_key'] !== null) {
                throw new \DomainException('contents.structure.conflict');
            }
            $rows[] = $entry;
        }
        return $this->withTitles(array_reverse($rows));
    }

    /** Bounded keyset listing; no body or draft data. */
    public function list(?string $after = null): array
    {
        if ($after !== null && !preg_match('/\A[0-9a-f]{32}\z/D', $after)) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        $query = $this->connection->createQueryBuilder()->select('id', 'kind', 'content_key')
            ->from('symsvel_contents')->where('NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_contents.id)')->orderBy('id', 'ASC')->setMaxResults(100);
        if ($after !== null) {
            $query->andWhere('id > :after')->setParameter('after', $after);
        }
        return $query->executeQuery()->fetchAllAssociative();
    }

    /** BO-only, bounded list metadata. No bodies, no public access grant. */
    public function listWithTitles(?string $after = null): array
    {
        return $this->withTitles($this->list($after));
    }

    private function withTitles(array $contents): array
    {
        if ($contents === []) {
            return [];
        }
        $titles = $this->connection->fetchAllAssociative(
            'SELECT l.content_id, l.locale, r.title
             FROM symsvel_content_locales l
             JOIN symsvel_content_revisions r ON r.content_id = l.content_id AND r.locale = l.locale
                AND r.revision = COALESCE(l.draft_revision, l.published_revision)
             WHERE l.content_id IN (?) ORDER BY l.content_id, l.locale',
            [array_column($contents, 'id')],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
        $byId = [];
        foreach ($titles as $row) {
            $byId[$row['content_id']][$row['locale']] = $row['title'];
        }
        foreach ($contents as &$content) {
            $content['titles'] = (object) ($byId[$content['id']] ?? []);
        }
        unset($content);
        return $contents;
    }

    public function find(string $id): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        $row = $this->connection->fetchAssociative('SELECT id, kind, content_key FROM symsvel_contents WHERE id = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_contents.id)', [$id]);
        return $row === false ? null : $row;
    }

    /** Identity-wide editorial policy; independent of the selected language. */
    public function revisionMode(string $id): array
    {
        if (!preg_match('/\\A[0-9a-f]{32}\\z/D', $id)) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        $row = $this->connection->fetchAssociative(
            'SELECT revision, revision_generation FROM symsvel_contents WHERE id = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_contents.id)',
            [$id],
        );
        if ($row === false) {
            throw new \DomainException('contents.locale.not_found');
        }
        return [
            'revision' => in_array($row['revision'], [true, 1, '1', 't', 'true'], true),
            'revision_generation' => (int) $row['revision_generation'],
        ];
    }

    /** Explicit policy change, never a deletion or a retroactive publication. */
    public function setRevisionMode(string $id, bool $enabled, int $expected, bool $confirmDisable = false): array
    {
        return $this->connection->transactional(function () use ($id, $enabled, $expected, $confirmDisable): array {
            $mode = $this->revisionMode($id);
            if ($mode['revision_generation'] !== $expected || ($mode['revision'] && !$enabled && !$confirmDisable)) {
                throw new \DomainException('contents.revision.conflict');
            }
            $next = self::next($expected);
            if ($this->connection->executeStatement(
                'UPDATE symsvel_contents SET revision = ?, revision_generation = ? WHERE id = ? AND revision_generation = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_contents.id)',
                [$enabled, $next, $id, $expected], [Types::BOOLEAN, Types::INTEGER, Types::STRING, Types::INTEGER],
            ) !== 1) {
                throw new \DomainException('contents.revision.conflict');
            }
            return ['revision' => $enabled, 'revision_generation' => $next];
        });
    }

    /** Serialize official publication with policy changes, even across languages. */
    private function reserveRevisionMode(string $id, array $mode): void
    {
        if ($this->connection->executeStatement(
            'UPDATE symsvel_contents SET revision_generation = ? WHERE id = ? AND revision_generation = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_contents.id)',
            [self::next($mode['revision_generation']), $id, $mode['revision_generation']],
        ) !== 1) {
            throw new \DomainException('contents.revision.conflict');
        }
    }

    /** Immutable official publication, distinct from a technical revision number. */
    private function recordOfficialVersion(string $id, string $locale, int $revision): void
    {
        if ($this->connection->fetchOne(
            'SELECT version_number FROM symsvel_content_official_versions WHERE content_id = ? AND locale = ? AND revision = ?',
            [$id, $locale, $revision],
        ) !== false) {
            return;
        }
        $last = $this->connection->fetchOne(
            'SELECT MAX(version_number) FROM symsvel_content_official_versions WHERE content_id = ? AND locale = ?',
            [$id, $locale],
        );
        $this->connection->insert('symsvel_content_official_versions', [
            'content_id' => $id, 'locale' => $locale, 'version_number' => self::next((int) $last),
            'revision' => $revision, 'published_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ], ['published_at' => Types::DATETIME_IMMUTABLE]);
    }

    /** Internal evidence metadata; callers must enforce access, including for trashed content. */
    public function officialVersions(string $id, string $locale, ?int $before = null): array
    {
        self::identity($id, $locale);
        if ($before !== null && ($before < 1 || $before > 2147483647)) {
            throw new \InvalidArgumentException('contents.revision.invalid');
        }
        $query = $this->connection->createQueryBuilder()
            ->select('version_number', 'revision', 'published_at')
            ->from('symsvel_content_official_versions')
            ->where('content_id = :id AND locale = :locale')
            ->setParameter('id', $id)->setParameter('locale', $locale)
            ->orderBy('version_number', 'DESC')->setMaxResults(50);
        if ($before !== null) {
            $query->andWhere('version_number < :before')->setParameter('before', $before);
        }
        return array_map(static fn (array $row): array => [
            'version_number' => (int) $row['version_number'],
            'revision' => (int) $row['revision'],
            'published_at' => $row['published_at'],
        ], $query->executeQuery()->fetchAllAssociative());
    }

    /** Current published revision's official number, if it has one. */
    public function hasOfficialVersions(string $id, string $locale): bool
    {
        self::identity($id, $locale);
        return $this->connection->fetchOne(
            'SELECT 1 FROM symsvel_content_official_versions WHERE content_id = ? AND locale = ?',
            [$id, $locale],
        ) !== false;
    }

    public function currentOfficialVersion(string $id, string $locale): ?int
    {
        self::identity($id, $locale);
        $number = $this->connection->fetchOne(
            'SELECT v.version_number FROM symsvel_content_locales l JOIN symsvel_content_official_versions v ON v.content_id = l.content_id AND v.locale = l.locale AND v.revision = l.published_revision WHERE l.content_id = ? AND l.locale = ?',
            [$id, $locale],
        );
        return $number === false ? null : (int) $number;
    }

    public function locales(string $id): array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        return $this->connection->fetchAllAssociative(
            'SELECT locale, slug, generation, draft_revision, published_revision FROM symsvel_content_locales WHERE content_id = ? ORDER BY locale', [$id],
        );
    }

    /** Internal lookup including retained definitions whose provider is no longer installed. */
    public function findByKey(string $key): ?array
    {
        if (strlen($key) > 160 || !preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/D', $key)) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, kind, content_key FROM symsvel_contents WHERE content_key = ?', [$key],
        );
        return $row === false ? null : $row;
    }

    public function addLocale(string $id, string $locale, string $slug): void
    {
        self::identity($id, $locale);
        if ($this->isTrashed($id)) throw new \DomainException('contents.locale.not_found');
        if (strlen($slug) > 160 || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
            throw new \InvalidArgumentException('contents.slug.invalid');
        }
        $this->connection->insert('symsvel_content_locales', [
            'content_id' => $id, 'locale' => $locale, 'slug' => $slug, 'generation' => 0,
        ]);
    }

    /** Create the identity, primary locale and first revision as one transaction. */
    public function createInitialDraft(string $kind, ?string $parent, string $locale, string $title, string $body, string $seoTitle, string $seoDescription, ?array $faqItems, bool $directPublish = false, bool $versioned = false): array
    {
        return $this->connection->transactional(function () use ($kind,$parent,$locale,$title,$body,$seoTitle,$seoDescription,$faqItems,$directPublish,$versioned): array {
            $id = $this->create($kind,null,$parent);
            if ($versioned) {
                $this->setRevisionMode($id, true, 0);
            }
            return ['id'=>$id] + $this->createTranslationDraft($id,$locale,$title,$body,$seoTitle,$seoDescription,$faqItems,$directPublish);
        });
    }

    /** The generated URL is reserved with the first revision, never changed on later edits. */
    public function createTranslationDraft(string $id,string $locale,string $title,string $body,string $seoTitle,string $seoDescription,?array $faqItems,bool $directPublish = false,?string $preferredSourceLocale = null,?array $expectedMediaSource = null): array
    {
        self::identity($id,$locale);
        self::text($title,255,true);
        return $this->connection->transactional(function () use ($id,$locale,$title,$body,$seoTitle,$seoDescription,$faqItems,$directPublish,$preferredSourceLocale,$expectedMediaSource): array {
            $entry = $this->find($id);
            if ($entry === null) throw new \DomainException('contents.locale.not_found');
            if (($entry['kind'] === 'faq') !== ($faqItems !== null)) throw new \InvalidArgumentException('contents.faq.invalid');
            // Prefer the initial (site primary) language, then the first
            // existing editorial locale with a revision. No live inheritance.
            $source = null;
            foreach ($this->locales($id) as $candidate) {
                if ($candidate['locale'] === $locale || ($candidate['draft_revision'] ?? $candidate['published_revision']) === null) continue;
                $source ??= $candidate['locale'];
                if ($candidate['locale'] === $preferredSourceLocale) {
                    $source = $candidate['locale'];
                    break;
                }
            }
            $attachments = [];
            $cover = null;
            $metadata = [];
            $sourceRevision = null;
            if ($source !== null) {
                $this->lockEditorialRows($id,$source);
                $state = $this->state($id,$source)['state'];
                $sourceRevision = $state->draftRevision ?? $state->publishedRevision;
                if ($sourceRevision === null) throw new \DomainException('contents.revision.conflict');
                $attachments = $this->attachmentIds($id,$source,$sourceRevision);
                $cover = $this->coverId($id,$source,$sourceRevision);
                // Keep editorial display names as starting values. Never
                // publish an untranslated alternative in another language.
                $metadata = array_map(static fn (array $item): array => array_replace($item,['alt'=>'']),
                    $this->imageMetadata($id,$source,$sourceRevision));
            }
            if ($expectedMediaSource !== null && ($expectedMediaSource['locale'] !== $source
                || $expectedMediaSource['revision'] !== $sourceRevision)) {
                throw new \DomainException('contents.revision.conflict');
            }
            $slug = $this->reserveGeneratedSlug($id,$locale,$title);
            $generation = $this->saveDraft($id,$locale,0,$title,$body,$seoTitle,$seoDescription,$faqItems,$attachments,$cover,$metadata);
            if ($directPublish) {
                $published = $this->publish($id,$locale,$generation,$generation);
                return ['locale'=>$locale,'slug'=>$slug,'generation'=>$published,'draft_revision'=>null,'published_revision'=>$generation];
            }
            return ['locale'=>$locale,'slug'=>$slug,'generation'=>$generation,'draft_revision'=>$generation];
        });
    }

    /** Read-only preview: the final reservation still owns uniqueness. */
    public function previewSlug(string $locale,string $title): string
    {
        self::identity(str_repeat('0',32),$locale);
        self::text($title,255,true);
        return rtrim(substr(self::slugBase($locale,$title),0,160),'-');
    }

    private static function slugBase(string $locale,string $title): string
    {
        // Native Symfony transliteration, shared by preview and reservation.
        $base = (new AsciiSlugger())->slug($title,'-',$locale)->lower()->toString();
        $base = trim((string) preg_replace('/[^a-z0-9]+/','-',$base),'-');
        return $base === '' ? 'content' : $base;
    }

    private function reserveGeneratedSlug(string $id,string $locale,string $title): string
    {
        $base = self::slugBase($locale,$title);
        for ($attempt=0;$attempt<4;++$attempt) {
            $suffix = match ($attempt) {0=>'',1=>'-'.substr($id,0,8),2=>'-'.$id,default=>'-'.$id.'-2'};
            $slug = rtrim(substr($base,0,160-strlen($suffix)),'-').$suffix;
            try {
                // A nested DBAL transaction uses a savepoint. A rejected unique
                // insert cannot poison the enclosing PostgreSQL transaction.
                $this->connection->transactional(function () use ($id,$locale,$slug): void {
                    $this->addLocale($id,$locale,$slug);
                });
                return $slug;
            } catch (UniqueConstraintViolationException $error) {
                if ($this->connection->fetchOne('SELECT content_id FROM symsvel_content_locales WHERE content_id = ? AND locale = ?',[$id,$locale]) !== false) {
                    throw new \DomainException('contents.revision.conflict',0,$error);
                }
                if ($attempt === 3) throw $error;
            }
        }
        throw new \LogicException('Unreachable slug reservation.');
    }

    /** @return array{generation: int, state: PublicationState} */
    public function state(string $id, string $locale): array
    {
        self::identity($id, $locale);
        $row = $this->connection->fetchAssociative(
            'SELECT generation, published_revision, draft_revision FROM symsvel_content_locales WHERE content_id = ? AND locale = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_content_locales.content_id)',
            [$id, $locale],
        );
        if ($row === false) {
            throw new \DomainException('contents.locale.not_found');
        }
        return [
            'generation' => (int) $row['generation'],
            'state' => new PublicationState(
                $row['published_revision'] === null ? null : (int) $row['published_revision'],
                $row['draft_revision'] === null ? null : (int) $row['draft_revision'],
            ),
        ];
    }

    /** Save a new immutable revision. The current published pointer is never changed. */
    public function saveDraft(string $id, string $locale, int $expectedGeneration, string $title, string $body, string $seoTitle = '', string $seoDescription = '', ?array $faqItems = null, ?array $attachments = null, string|false|null $cover = false, ?array $imageMetadata = null): int
    {
        self::identity($id, $locale);
        self::text($title, 255, true);
        self::text($body, 1000000);
        self::text($seoTitle, 255);
        self::text($seoDescription, 4096);
        $next = self::next($expectedGeneration);

        return $this->connection->transactional(function () use ($id, $locale, $expectedGeneration, $next, $title, $body, $seoTitle, $seoDescription, $faqItems, $attachments, $cover, $imageMetadata): int {
            $this->lockEditorialRows($id, $locale);
            $faqJson = null;
            if ($faqItems !== null) {
                if (($this->find($id)['kind'] ?? null) !== 'faq') {
                    throw new \InvalidArgumentException('contents.faq.invalid');
                }
                $faqJson = json_encode(FaqItems::normalize($faqItems), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $state = $this->state($id, $locale)['state'];
            $source = $state->draftRevision ?? $state->publishedRevision;
            $selected = $attachments ?? ($source === null ? [] : $this->attachmentIds($id, $locale, $source));
            // Omission preserves the previous cover; explicit null removes it.
            $selectedCover = $cover === false ? ($source === null ? null : $this->coverId($id, $locale, $source)) : $cover;
            // A cover is a dedicated media role, not a second gallery entry.
            self::assertAttachmentList($selected);
            if ($selectedCover !== null) $selected = array_values(array_filter($selected,static fn (string $upload):bool=>$upload!==$selectedCover));
            $mediaIds = $selectedCover === null ? $selected : [...$selected, $selectedCover];
            $previous = $source === null ? [] : $this->imageMetadata($id, $locale, $source);
            $metadata = $imageMetadata ?? array_values(array_filter($previous, static fn(array $item): bool => in_array($item['id'], $mediaIds, true)));
            $metadata = ImageMetadata::normalize($metadata);
            if ($metadata !== []) {
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT u.id, d.original_name, d.mime_type FROM symsvel_content_uploads u
                     JOIN symsvel_documents d ON d.id = u.document_id
                     WHERE u.content_id = ? AND d.visibility = ? AND d.state = ? AND u.preparing_usage IS NULL
                     AND u.id IN ('.implode(',', array_fill(0, max(1, count($mediaIds)), '?')).')',
                    [$id, 'private', 'ready', ...($mediaIds === [] ? [''] : $mediaIds)],
                );
                ImageMetadata::assertSelection($metadata, $rows, self::COVER_TYPES);
            }
            // Reserve the next generation with a compare-and-swap before inserting the revision.
            $this->compareAndSwap($id, $locale, $expectedGeneration, [
                'generation' => $next, 'draft_revision' => $next,
            ]);
            $this->connection->insert('symsvel_content_revisions', [
                'content_id' => $id, 'locale' => $locale, 'revision' => $next,
                'title' => $title, 'body' => $body, 'seo_title' => $seoTitle, 'seo_description' => $seoDescription,
                'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                'faq_items' => $faqJson,
                'image_metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ], ['created_at' => Types::DATETIME_IMMUTABLE]);

            $this->insertAttachments($id, $locale, $next, $selected);
            if ($selectedCover !== null) $this->insertCover($id, $locale, $next, $selectedCover);
            $this->pruneSupersededRevisions($id, $locale);
            return $next;
        });
    }

    /** Save and promote using the existing revision engine in one outer transaction. */
    public function saveAndPublish(string $id, string $locale, int $expectedGeneration, string $title, string $body, string $seoTitle = '', string $seoDescription = '', ?array $faqItems = null, ?array $attachments = null, string|false|null $cover = false, ?array $imageMetadata = null): int
    {
        return $this->connection->transactional(function () use ($id, $locale, $expectedGeneration, $title, $body, $seoTitle, $seoDescription, $faqItems, $attachments, $cover, $imageMetadata): int {
            $draft = $this->saveDraft($id, $locale, $expectedGeneration, $title, $body, $seoTitle, $seoDescription, $faqItems, $attachments, $cover, $imageMetadata);
            return $this->publish($id, $locale, $draft, $draft);
        });
    }

    /** Internal revision data; callers authorize access, including historical evidence after trash. */
    public function imageMetadata(string $id, string $locale, int $revision): array
    {
        self::identity($id, $locale);
        $json = $this->connection->fetchOne(
            'SELECT image_metadata FROM symsvel_content_revisions WHERE content_id = ? AND locale = ? AND revision = ?',
            [$id, $locale, $revision],
        );
        return $json === false || $json === null ? [] : ImageMetadata::normalize(json_decode($json, true, 16, JSON_THROW_ON_ERROR));
    }

    /** Exact revision reference, including historical unavailable files. */
    public function coverId(string $id, string $locale, int $revision): ?string
    {
        self::identity($id, $locale);
        $value = $this->connection->fetchOne(
            'SELECT upload_id FROM symsvel_content_revision_covers WHERE content_id = ? AND locale = ? AND revision = ?',
            [$id, $locale, $revision],
        );
        return $value === false ? null : $value;
    }

    public const COVER_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

    /** Immutable revision metadata, never a public access grant. */
    public function cover(string $id, string $locale, int $revision): ?array
    {
        self::identity($id, $locale);
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, d.original_name, d.mime_type, d.size
             FROM symsvel_content_revision_covers r
             JOIN symsvel_content_uploads u ON u.id = r.upload_id AND u.content_id = r.content_id
             JOIN symsvel_documents d ON d.id = u.document_id
             WHERE r.content_id = ? AND r.locale = ? AND r.revision = ? AND d.visibility = ? AND d.state = ? AND u.preparing_usage IS NULL',
            [$id, $locale, $revision, 'private', 'ready'],
        );
        if ($row === false || !in_array($row['mime_type'], self::COVER_TYPES, true)) return null;
        return ImageMetadata::present(['id'=>$row['id'], 'originalName'=>$row['original_name'], 'mimeType'=>$row['mime_type'], 'size'=>(int)$row['size'], 'visibility'=>'private'], $this->imageMetadata($id, $locale, $revision));
    }

    /**
     * Exact generation retained by a revision, not a public access grant.
     * Null means a legacy reference or a non-raster attachment.
     */
    public function revisionImageGenerationId(string $id,string $locale,int $revision,string $upload,\SymSvel\Module\Documents\Image\ImageUsage $usage): ?string
    {
        self::identity($id,$locale);
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$upload) || $revision < 1) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $table = $usage === \SymSvel\Module\Documents\Image\ImageUsage::Cover
            ? 'symsvel_content_revision_covers' : 'symsvel_content_revision_documents';
        $value = $this->connection->fetchOne(
            'SELECT generation_id FROM '.$table.' WHERE content_id = ? AND locale = ? AND revision = ? AND upload_id = ?',
            [$id,$locale,$revision,$upload],
        );
        return $value === false || $value === null ? null : $value;
    }

    /**
     * Resolve the exact role under editorial locks, within the revision
     * transaction. A managed upload cannot fall back to another usage or
     * the private original. Legacy uploads retain their compatible path.
     *
     * @return array{mime_type:string,generation_id:?string}
     */
    private function selection(string $id,string $locale,string $upload,string $usage): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT d.mime_type,u.variants_required,b.generation_id AS bound_id,g.id AS ready_id
             FROM symsvel_content_uploads u
             JOIN symsvel_documents d ON d.id = u.document_id
             LEFT JOIN symsvel_content_image_generations b ON b.upload_id = u.id AND b.image_usage = ?
             LEFT JOIN symsvel_image_generations g ON g.id = b.generation_id AND g.original_id = d.id
                 AND g.original_sha256 = d.sha256 AND g.image_usage = b.image_usage AND g.state = ?
             WHERE u.id = ? AND u.content_id = ? AND d.visibility = ? AND d.state = ? AND u.preparing_usage IS NULL',
            [$usage,'ready',$upload,$id,'private','ready'],
        );
        if ($row === false || ($row['bound_id'] !== null && $row['ready_id'] === null)) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $raster = in_array($row['mime_type'],self::COVER_TYPES,true);
        // Treat every representation except canonical false as required.
        // DBAL drivers may represent BOOLEAN as bool, integer or text.
        if ($raster && !in_array($row['variants_required'],[false,0,'0','f'],true) && $row['ready_id'] === null) {
            throw new \DomainException('contents.documents.recovery_conflict');
        }
        if (!$raster && $row['bound_id'] !== null) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        return ['mime_type'=>$row['mime_type'],'generation_id'=>$row['ready_id']];
    }

    private function insertCover(string $id, string $locale, int $revision, string $upload): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $upload) || !in_array($this->find($id)['kind'] ?? null, ['page','section','faq'], true)) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $selection = $this->selection($id,$locale,$upload,'cover');
        if (!in_array($selection['mime_type'], self::COVER_TYPES, true)) throw new \InvalidArgumentException('contents.documents.invalid');
        $this->connection->insert('symsvel_content_revision_covers', [
            'content_id'=>$id,'locale'=>$locale,'revision'=>$revision,'upload_id'=>$upload,
            'generation_id'=>$selection['generation_id'],
        ]);
    }

    /** Internal revision metadata only, never an access grant. */
    public function attachmentIds(string $id, string $locale, int $revision): array
    {
        self::identity($id, $locale);
        return $this->connection->fetchFirstColumn(
            'SELECT upload_id FROM symsvel_content_revision_documents WHERE content_id = ? AND locale = ? AND revision = ? ORDER BY sort_order',
            [$id, $locale, $revision],
        );
    }

    /** Immutable revision attachment presentation, never a public access grant. */
    public function attachments(string $id, string $locale, int $revision): array
    {
        self::identity($id, $locale);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, d.original_name, d.mime_type, d.size
             FROM symsvel_content_revision_documents r
             JOIN symsvel_content_uploads u ON u.id = r.upload_id AND u.content_id = r.content_id
             JOIN symsvel_documents d ON d.id = u.document_id
             WHERE r.content_id = ? AND r.locale = ? AND r.revision = ? AND d.visibility = ? AND d.state = ? AND u.preparing_usage IS NULL
             AND NOT EXISTS (SELECT 1 FROM symsvel_content_revision_covers cv WHERE cv.content_id=r.content_id AND cv.locale=r.locale AND cv.revision=r.revision AND cv.upload_id=r.upload_id)
             ORDER BY r.sort_order',
            [$id, $locale, $revision, 'private', 'ready'],
        );
        $metadata = $this->imageMetadata($id, $locale, $revision);
        return array_map(static fn (array $row): array => ImageMetadata::present([
            'id'=>$row['id'], 'originalName'=>$row['original_name'], 'mimeType'=>$row['mime_type'],
            'size'=>(int) $row['size'], 'visibility'=>'private',
        ], $metadata), $rows);
    }

    private static function assertAttachmentList(array $attachments): void
    {
        if (!array_is_list($attachments) || count($attachments) > 50) {
            throw new \InvalidArgumentException('contents.documents.invalid');
        }
        $seen = [];
        foreach ($attachments as $upload) {
            if (!is_string($upload) || !preg_match('/\A[0-9a-f]{32}\z/D', $upload) || isset($seen[$upload])) {
                throw new \InvalidArgumentException('contents.documents.invalid');
            }
            $seen[$upload] = true;
        }
    }

    private function insertAttachments(string $id, string $locale, int $revision, array $attachments): void
    {
        self::assertAttachmentList($attachments);
        foreach ($attachments as $position => $upload) {
            $selection = $this->selection($id,$locale,$upload,'gallery');
            $this->connection->insert('symsvel_content_revision_documents', [
                'content_id' => $id, 'locale' => $locale, 'revision' => $revision,
                'upload_id' => $upload, 'sort_order' => $position,
                'generation_id'=>$selection['generation_id'],
            ]);
        }
    }

    public function publish(string $id, string $locale, int $expectedGeneration, int $expectedDraft): int
    {
        self::identity($id, $locale);
        $next = self::next($expectedGeneration);

        return $this->connection->transactional(function () use ($id, $locale, $expectedGeneration, $expectedDraft, $next): int {
            $this->lockEditorialRows($id, $locale);
            $current = $this->state($id, $locale);
            if ($current['generation'] !== $expectedGeneration) {
                throw new \DomainException('contents.revision.conflict');
            }
            $mode = $this->revisionMode($id);
            $alreadyPublished = $mode['revision'] && $current['state']->draftRevision === null
                && $current['state']->publishedRevision === $expectedDraft;
            if ((!$alreadyPublished && $current['state']->draftRevision !== $expectedDraft)
                || $this->revision($id, $locale, $expectedDraft) === null) {
                throw new \DomainException('contents.revision.conflict');
            }
            $published = $alreadyPublished ? $current['state'] : $current['state']->publish($expectedDraft);
            $this->compareAndSwap($id, $locale, $expectedGeneration, [
                'generation' => $next, 'draft_revision' => null, 'published_revision' => $published->publishedRevision,
            ]);
            $this->reserveRevisionMode($id, $mode);
            if ($mode['revision']) {
                $this->recordOfficialVersion($id, $locale, $expectedDraft);
            }
            $this->pruneSupersededRevisions($id, $locale);

            return $next;
        });
    }

    public function unpublish(string $id, string $locale, int $expectedGeneration, int $expectedPublished): int
    {
        self::identity($id, $locale);
        $next = self::next($expectedGeneration);
        return $this->connection->transactional(function () use ($id, $locale, $expectedGeneration, $expectedPublished, $next): int {
            $this->lockEditorialRows($id, $locale);
            $current = $this->state($id, $locale);
            if ($current['generation'] !== $expectedGeneration
                || $current['state']->publishedRevision !== $expectedPublished
                || $this->revision($id, $locale, $expectedPublished) === null) {
                throw new \DomainException('contents.revision.conflict');
            }
            $withdrawn = $current['state']->unpublish($expectedPublished);
            $this->compareAndSwap($id, $locale, $expectedGeneration, [
                'generation' => $next, 'published_revision' => null, 'draft_revision' => $withdrawn->draftRevision,
            ]);
            $this->pruneSupersededRevisions($id, $locale);
            return $next;
        });
    }

    /** Internal read; callers must enforce visibility and safe rendering. */
    public function published(string $id, string $locale): ?array
    {
        self::identity($id, $locale);
        $row = $this->connection->fetchAssociative(
            'SELECT r.* FROM symsvel_content_locales l JOIN symsvel_content_revisions r ON r.content_id = l.content_id AND r.locale = l.locale AND r.revision = l.published_revision WHERE l.content_id = ? AND l.locale = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = l.content_id)',
            [$id, $locale],
        );
        return $row === false ? null : $row;
    }

    /** Bounded history metadata, newest first; revision numbers may contain gaps. */
    public function history(string $id, string $locale, ?int $before = null): array
    {
        $this->state($id, $locale);
        if ($before !== null && ($before < 1 || $before > 2147483647)) {
            throw new \InvalidArgumentException('contents.revision.invalid');
        }
        $query = $this->connection->createQueryBuilder()
            ->select('revision', 'title', 'created_at')
            ->from('symsvel_content_revisions')
            ->where('content_id = :id AND locale = :locale')
            ->setParameter('id', $id)->setParameter('locale', $locale)
            ->orderBy('revision', 'DESC')->setMaxResults(50);
        if ($before !== null) {
            $query->andWhere('revision < :before')->setParameter('before', $before);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();
        foreach ($rows as &$row) {
            $row['revision'] = (int) $row['revision'];
        }
        unset($row);
        return $rows;
    }

    /** Internal history/preview read, not a public endpoint. */
    public function revision(string $id, string $locale, int $revision): ?array
    {
        self::identity($id, $locale);
        if ($revision < 1) {
            throw new \InvalidArgumentException('contents.revision.invalid');
        }
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM symsvel_content_revisions WHERE content_id = ? AND locale = ? AND revision = ? AND NOT EXISTS (SELECT 1 FROM symsvel_content_trash t WHERE t.content_id = symsvel_content_revisions.content_id)',
            [$id, $locale, $revision],
        );
        return $row === false ? null : $row;
    }

    /** Lock before reading, in the same locale/identity order as acceptance.
     * No-op writes work on all supported engines; affected-row counts vary.
     * CAS remains mandatory, including when a caller owns an older snapshot.
     */
    public function lockEditorialRows(string $id, string $locale): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        $this->connection->executeStatement(
            'UPDATE symsvel_content_locales SET generation = generation WHERE content_id = ? AND locale = ?',
            [$id, $locale],
        );
        $this->connection->executeStatement(
            'UPDATE symsvel_contents SET revision_generation = revision_generation WHERE id = ?',
            [$id],
        );
    }

    /** Called only after a successful editorial write under locale-then-identity locks.
     * Keep working/public pointers and all official revisions, regardless of current mode.
     * Remove relations before technical rows; restrictive official/evidence FKs remain.
     * Never delete upload reservations, document metadata or physical files here.
     */
    private function pruneSupersededRevisions(string $id, string $locale): void
    {
        $state = $this->state($id, $locale)['state'];
        $condition = 'content_id = ? AND locale = ? AND revision NOT IN (
            SELECT revision FROM symsvel_content_official_versions WHERE content_id = ? AND locale = ?
        )';
        $parameters = [$id, $locale, $id, $locale];
        foreach (array_unique(array_filter([$state->draftRevision, $state->publishedRevision], static fn ($value): bool => $value !== null)) as $keep) {
            $condition .= ' AND revision <> ?';
            $parameters[] = $keep;
        }
        foreach (['symsvel_content_revision_covers', 'symsvel_content_revision_documents', 'symsvel_content_revisions'] as $table) {
            $this->connection->executeStatement('DELETE FROM '.$table.' WHERE '.$condition, $parameters);
        }
    }

    private function compareAndSwap(string $id, string $locale, int $expected, array $values): void
    {
        if ($this->connection->update('symsvel_content_locales', $values, [
            'content_id' => $id, 'locale' => $locale, 'generation' => $expected,
        ]) !== 1) {
            throw new \DomainException('contents.revision.conflict');
        }
    }

    private static function next(int $generation): int
    {
        if ($generation < 0 || $generation >= 2147483647) {
            throw new \InvalidArgumentException('contents.revision.invalid');
        }
        return $generation + 1;
    }

    private static function identity(string $id, string $locale): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id) || !preg_match('/\A[a-z]{2,4}(?:-[a-z0-9]{2,8})*\z/D', $locale) || strlen($locale) > 20) {
            throw new \InvalidArgumentException('contents.identity.invalid');
        }
    }

    private static function text(string $value, int $maxBytes, bool $required = false): void
    {
        if (strlen($value) > $maxBytes || !preg_match('//u', $value) || str_contains($value, "\0") || ($required && trim($value) === '')) {
            throw new \InvalidArgumentException('contents.text.invalid');
        }
    }
}
