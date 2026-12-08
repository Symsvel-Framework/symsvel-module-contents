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
