<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Integration;

use Doctrine\DBAL\Connection;
use DoctrineMigrations\Version20261208163000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Contents\Persistence\ContentRepository;

final class ContentStructureTest extends TestCase
{
    private Connection $connection;
    private ContentRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new ContentRepository($this->connection);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
    }

    public function testSectionAndArticleOrderAndStablePublishedIdentity(): void
    {
        $r = $this->repository;
        self::assertSame(['generation'=>0,'items'=>[],'next'=>null], $r->structure('section',null));
        $root = $r->create('section');
        $other = $r->create('section');
        $child = $r->create('section',null,$root);
        $a = $r->create('page',null,$root);
        $b = $r->create('page',null,$root);
        $solo = $r->create('page');
        $declared = $r->create('page','project.declared');
        $r->addLocale($a,'abcd','article');
        $r->saveDraft($a,'abcd',0,'Title','Published');
        $r->publish($a,'abcd',1,1);
        $r->saveDraft($a,'abcd',2,'Draft','Working');
        self::assertSame(6,$r->structureGeneration());
        self::assertSame([$root,$other],array_column($r->structure('section',null)['items'],'id'));
        self::assertSame([$child],array_column($r->structure('section',$root)['items'],'id'));
        self::assertSame([$a,$b],array_column($r->structure('page',$root)['items'],'id'));
        self::assertSame([$solo],array_column($r->structure('page',null)['items'],'id'));
        self::assertSame([$root],array_column($r->breadcrumbs($a),'id'));
        self::assertSame(['abcd'=>'Draft'],(array)$r->structure('page',$root)['items'][0]['titles']);
        self::assertSame(7,$r->move($b,$root,$a,6));
        self::assertSame([$b,$a],array_column($r->structure('page',$root)['items'],'id'));
        self::assertSame(8,$r->move($root,$other,null,7));
        self::assertSame([$other,$root],array_column($r->breadcrumbs($a),'id'));
        self::assertSame(9,$r->move($a,null,$solo,8));
        self::assertSame([$a,$solo],array_column($r->structure('page',null)['items'],'id'));
        self::assertSame([$b],array_column($r->structure('page',$root)['items'],'id'));
        self::assertSame(0,$r->structureEntry($b)['sort_order']);
        self::assertSame('Published',$r->published($a,'abcd')['body']);
        self::assertSame('Working',$r->revision($a,'abcd',3)['body']);
        self::assertSame(3,$r->state($a,'abcd')['generation']);
        self::assertSame($declared,$r->findByKey('project.declared')['id']);
    }

    public function testDirectChildCountsIgnorePaginationGrandchildrenAndTrash(): void
    {
        $r=$this->repository;
        $root=$r->create('section');
        $sub=$r->create('section',null,$root);
        $r->create('page',null,$sub);
        $ids=[];
        for ($i=0;$i<102;++$i) $ids[]=$r->create('page',null,$root);
        self::assertSame(['section'=>1,'page'=>102],$r->childCounts($root));
        self::assertCount(100,$r->structure('page',$root)['items']);
        $r->move($ids[0],null,null,$r->structureGeneration());
        $r->delete($ids[1],'trash',null,$r->structureGeneration());
        self::assertSame(['section'=>1,'page'=>100],$r->childCounts($root));
        $r->restoreTrash($ids[1],$r->structureGeneration());
        self::assertSame(['section'=>1,'page'=>101],$r->childCounts($root));
    }

    public function testRejectsCyclesWrongParentsDeclaredContentAndStaleWritesAtomically(): void
    {
        $r = $this->repository;
        $root = $r->create('section');
        $child = $r->create('section',null,$root);
        $article = $r->create('page',null,$child);
        $declared = $r->create('section','project.declared');
        $legal = $r->create('legal');
        $generation = $r->structureGeneration();
        foreach ([
            fn ()=>$r->move($root,$child,null,$generation),
            fn ()=>$r->move($root,$root,null,$generation),
            fn ()=>$r->move($child,$article,null,$generation),
            fn ()=>$r->move($child,$declared,null,$generation),
            fn ()=>$r->move($declared,null,null,$generation),
            fn ()=>$r->move($legal,$child,null,$generation),
            fn ()=>$r->move($article,null,$root,$generation),
            fn ()=>$r->create('page',null,$article),
            fn ()=>$r->create('faq',null,$root),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('Expected invalid structure.');
            } catch (\InvalidArgumentException) {
                self::assertSame($generation,$r->structureGeneration());
            }
        }
        try {
            $r->move($article,null,null,$generation-1);
            self::fail('Expected stale structure.');
        } catch (\DomainException $e) {
            self::assertSame('contents.structure.conflict',$e->getMessage());
        }
        self::assertSame($child,$r->structureEntry($article)['parent_id']);
        self::assertSame($root,$r->structureEntry($child)['parent_id']);
        self::assertNull($r->structureEntry($root)['parent_id']);
    }

    public function testDeletionMovesChildrenAtomicallyAndPreservesTheirRevisions(): void
    {
        $r=$this->repository;
        $root=$r->create('section');
        $target=$r->create('section');
        $existing=$r->create('section',null,$target);
        $sub=$r->create('section',null,$root);
        $nested=$r->create('page',null,$sub);
        $article=$r->create('page',null,$root);
        $r->addLocale($article,'fr','article');
        $r->saveDraft($article,'fr',0,'Article','Body');
        $r->publish($article,'fr',1,1);
        $generation=$r->structureGeneration();
        self::assertSame(['generation'=>$generation,'sections'=>1,'articles'=>2],$r->deletionPlan($root));
        foreach ([$root,$sub,$article] as $invalid) {
            try {$r->delete($root,'move',$invalid,$generation);self::fail('Invalid destination');}
            catch (\InvalidArgumentException) {self::assertSame($generation,$r->structureGeneration());}
        }
        try {$r->delete($root,'trash',null,$generation-1);self::fail('Stale deletion');}
        catch (\DomainException) {self::assertFalse($r->isTrashed($root));}
        self::assertSame($generation+1,$r->delete($root,'move',$target,$generation));
        self::assertNull($r->find($root));
        self::assertSame([$existing,$sub],array_column($r->structure('section',$target)['items'],'id'));
        self::assertSame([$article],array_column($r->structure('page',$target)['items'],'id'));
        self::assertSame($sub,$r->structureEntry($nested)['parent_id']);
        self::assertSame('Article',$r->published($article,'fr')['title']);
        self::assertSame(2,$r->state($article,'fr')['generation']);
        $r->delete($target,'move',null,$r->structureGeneration());
        self::assertSame([$existing,$sub],array_column($r->structure('section',null)['items'],'id'));
        self::assertSame([$article],array_column($r->structure('page',null)['items'],'id'));
        self::assertSame($sub,$r->structureEntry($nested)['parent_id']);
    }

    public function testTrashRecursivelyRemovesActiveIdentitiesWithoutDestroyingHistory(): void
    {
        $r=$this->repository;
        $root=$r->create('section');
        $child=$r->create('section',null,$root);
        $article=$r->create('page',null,$child);
        $declared=$r->create('page','project.required');
        $r->addLocale($article,'fr','article');
        $r->saveDraft($article,'fr',0,'Article','Body');
        $r->publish($article,'fr',1,1);
        $generation=$r->structureGeneration();
        try {$r->delete($declared,'trash',null,$generation);self::fail('Declared content deleted');}
        catch (\InvalidArgumentException) {self::assertSame($generation,$r->structureGeneration());}
        $r->delete($root,'trash',null,$generation);
        foreach ([$root,$child,$article] as $id) {
            self::assertTrue($r->isTrashed($id));
            self::assertNull($r->find($id));
            self::assertNull($r->structureEntry($id));
            self::assertNotContains($id,array_column($r->list(),'id'));
        }
        self::assertNull($r->published($article,'fr'));
        self::assertNull($r->revision($article,'fr',1));
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_revisions WHERE content_id = ?',[$article]));
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT draft_revision FROM symsvel_content_locales WHERE content_id = ?',[$article]));
        try {$r->saveDraft($article,'fr',3,'Resurrect','Body');self::fail('Trashed content writable');}
        catch (\DomainException) {}
        self::assertSame($declared,$r->findByKey('project.required')['id']);
        $trash=$r->trash();
        self::assertCount(3,$trash['items']);
        self::assertSame([$root],array_values(array_unique(array_column($trash['items'],'batch_id'))));
        $r->restoreTrash($root,$trash['generation']);
        self::assertSame([], $r->trash()['items']);
        self::assertSame($child,$r->structureEntry($article)['parent_id']);
        self::assertNull($r->published($article,'fr'));
        self::assertSame(1,$r->state($article,'fr')['state']->draftRevision);
        self::assertSame('Article',$r->revision($article,'fr',1)['title']);
    }

    public function testLegacyRowsRemainRootAndMigrationKeepsEditorialData(): void
    {
        $r = $this->repository;
        $id = $r->create('page');
        $r->addLocale($id,'en','existing');
        $r->saveDraft($id,'en',0,'Existing','Body');
        $r->publish($id,'en',1,1);
        // Existing rows have no parent and the deterministic default position.
        $manager = $this->connection->createSchemaManager();
        $migration = new Version20261208163000($this->connection,new NullLogger());
        foreach (['down','up'] as $direction) {
            $from = $manager->introspectSchema();
            $to = clone $from;
            $migration->$direction($to);
            foreach ($this->connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($from,$to)) as $sql) {
                $this->connection->executeStatement($sql);
            }
        }
        self::assertSame(0,$r->structureGeneration());
        self::assertSame(0,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_positions'));
        self::assertSame([$id],array_column($r->structure('page',null)['items'],'id'));
        self::assertNull($r->structureEntry($id)['parent_id']);
        self::assertSame('Existing',$r->published($id,'en')['title']);
        self::assertSame(2,$r->state($id,'en')['generation']);
        $next = $r->create('page');
        self::assertSame([$id,$next],array_column($r->structure('page',null)['items'],'id'));
        self::assertSame(2,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_positions'));
        self::assertSame('Existing',$r->published($id,'en')['title']);
    }
}
