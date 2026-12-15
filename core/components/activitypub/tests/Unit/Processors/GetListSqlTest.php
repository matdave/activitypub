<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Controllers\NodeInfo\NodeInfo;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\User;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Actor\GetList as ActorGetList;
use MatDave\ActivityPub\Processors\Follower\GetList as FollowerGetList;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Outbound\GetList as OutboundGetList;
use MatDave\ActivityPub\Processors\User\GetList as UserGetList;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\CompiledSql;
use MatDave\ActivityPub\Tests\Support\CompilingModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\SqlMetadata;
use PHPUnit\Framework\TestCase;

/**
 * The compiled SQL of the manager grids and the controllers the soft-delete
 * work touched. The PHP-evaluating doubles cannot see the where([]) artefact
 * of the package GetList trait (it records no condition and evaluates as
 * "everything"), so these tests compile the real vendored xPDO builder with
 * no database and reject the illegal shapes: an empty group, a leading AND.
 */
final class GetListSqlTest extends TestCase
{
    private static function processorModx(bool $softDeleteReady): CompilingModx
    {
        $modx = new CompilingModx(['site_url' => Seeds::SITE_URL]);
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->modx = $modx;
        $property = new \ReflectionProperty(Service::class, 'tableProbes');
        $property->setValue($service, [Service::class . '::deletedon' => $softDeleteReady]);
        $modx->services->items['activitypub'] = $service;
        return $modx;
    }

    private static function compileActorGrid(bool $softDeleteReady, array $props = []): string
    {
        $modx = self::processorModx($softDeleteReady);
        $query = CompiledSql::query(Actor::class);
        ActorGetList::getInstance($modx, ActorGetList::class, $props)->prepareQueryBeforeCount($query);
        return CompiledSql::render($query);
    }

    private static function assertLegal(string $sql): void
    {
        self::assertSame([], CompiledSql::violations($sql), "illegal WHERE shape in: {$sql}");
    }

    public function test_the_actor_grid_compiles_the_deleted_filter_exactly(): void
    {
        $sql = self::compileActorGrid(true);

        self::assertLegal($sql);
        self::assertStringContainsString('WHERE `Actor`.`deletedon` IS NULL', $sql);
        self::assertStringNotContainsString('( `Actor`.`deletedon`', $sql);
    }

    public function test_showdeleted_compiles_no_deleted_filter(): void
    {
        $sql = self::compileActorGrid(true, ['showdeleted' => 1]);

        self::assertLegal($sql);
        self::assertStringNotContainsString('deletedon', $sql);
    }

    public function test_pre_upgrade_compiles_no_deleted_filter(): void
    {
        $sql = self::compileActorGrid(false);

        self::assertLegal($sql);
        self::assertStringNotContainsString('deletedon', $sql);
    }

    public function test_the_user_combo_compiles_legal_conditions(): void
    {
        $modx = self::processorModx(true);
        $query = CompiledSql::query(User::class);
        UserGetList::getInstance($modx, UserGetList::class, ['query' => 'a'])
            ->prepareQueryBeforeCount($query);
        $sql = CompiledSql::render($query);

        self::assertLegal($sql);
        self::assertStringContainsString('`Actor`.`id` IS NULL', $sql);
        self::assertMatchesRegularExpression('/IS NULL AND\s+\(/', $sql);
    }

    public function test_the_sibling_grids_compile_legal_sql(): void
    {
        $modx = self::processorModx(true);
        foreach ([InboundGetList::class, OutboundGetList::class, ActivityGetList::class, FollowerGetList::class] as $class) {
            $processor = $class::getInstance($modx, $class, []);
            $query = CompiledSql::query($processor->classKey);
            $processor->prepareQueryBeforeCount($query);
            self::assertLegal(CompiledSql::render($query));
        }
    }

    public function test_the_activity_grid_selects_the_joined_actor_columns(): void
    {
        $modx = new SelectingGridModx(['site_url' => Seeds::SITE_URL]);
        $query = CompiledSql::query(Activity::class, $modx->metadata);
        ActivityGetList::getInstance($modx, ActivityGetList::class, [])->prepareQueryBeforeCount($query);
        $sql = CompiledSql::render($query);

        self::assertLegal($sql);
        self::assertStringContainsString('LEFT JOIN ap_actor `Actor`', $sql);
        self::assertStringContainsString('LEFT JOIN site_content `Resource`', $sql);
        self::assertStringContainsString('LEFT JOIN ap_status `Status`', $sql);
        self::assertStringContainsString('Actor.actor_deletedon', $sql);
        self::assertStringContainsString('Actor.actor_username', $sql);
        self::assertStringContainsString('Resource.resource_pagetitle', $sql);
        self::assertStringContainsString('Status.status_content', $sql);
        self::assertStringContainsString('Status.status_audience', $sql);
    }

    public function test_the_status_grid_compiles_legal_sql(): void
    {
        $modx = self::processorModx(true);
        $processor = \MatDave\ActivityPub\Processors\Status\GetList::getInstance(
            $modx,
            \MatDave\ActivityPub\Processors\Status\GetList::class,
            []
        );
        $processor->initialize();
        $query = CompiledSql::query(\MatDave\ActivityPub\Model\Status::class);
        $processor->prepareQueryBeforeCount($query);
        $sql = CompiledSql::render($query);

        self::assertLegal($sql);
        self::assertStringContainsString('`Status`.`actor`', $sql);
    }

    public function test_nodeinfo_compiles_the_deleted_actor_exclusion_legally(): void
    {
        $modx = new CompilingModx([
            'site_url' => Seeds::SITE_URL,
            'site_name' => 'Test site',
            'site_start' => 1,
            'activitypub.nodeName' => 'Test site',
            'activitypub.nodeDescription' => 'A test install',
        ]);
        $deleted = new FakeActor(['id' => 5, 'username' => 'old']);
        $deleted->modx = $modx;
        $deleted->set('deletedon', 123);
        $modx->deletedActorRows = [$deleted];

        $controller = new NodeInfo($modx, new FakeFactory(), new Configuration());
        $controller->get(new ServerRequest('GET', Seeds::SITE_URL . '/nodeinfo/2.0'));

        self::assertNotEmpty($modx->compiledQueries);
        foreach ($modx->compiledQueries as $sql) {
            self::assertLegal($sql);
            self::assertStringContainsString('`Activity`.`actor` NOT IN (5)', $sql);
        }
    }

    public function test_the_inbox_query_compiles_legal_sql(): void
    {
        $modx = new CompilingModx(['site_url' => Seeds::SITE_URL]);
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $activity = new FakeActivity(['id' => 1, 'actor' => 1, 'resource' => 12, 'createdon' => 100]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([]),
            new HttpFactory(),
        );
        $request = (new ServerRequest('GET', Seeds::SITE_URL . '/activitypub/users/alice/inbox'))
            ->withAttribute('alias', 'alice');
        $inbox->get($request);

        self::assertNotEmpty($modx->compiledQueries);
        $sql = $modx->compiledQueries[0];
        self::assertLegal($sql);
        self::assertStringContainsString('`Inbound`.`resource` IN (12)', $sql);
        self::assertStringContainsString('`Inbound`.`target`', $sql);
    }
}

/**
 * Compiles the real select list: the shared CompilingModx answers `*` for
 * every class, so the joined, prefixed columns never reach the SQL. This
 * double renders the metadata fields with the alias prefix the package
 * GetList trait passes, as MODX does.
 */
final class SelectingGridModx extends FakeModx
{
    public SqlMetadata $metadata;

    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $this->metadata = new SqlMetadata();
    }

    public function getSelectColumns($className, $tableAlias = '', $columnPrefix = '', $columns = [], $exclude = false)
    {
        $selected = [];
        foreach (array_keys($this->metadata->getFieldMeta((string)$className)) as $field) {
            $column = $tableAlias . '.' . $columnPrefix . $field;
            $selected[$column] = $column;
        }
        return $selected;
    }

    public function newQuery($className, $criteria = null, $cacheFlag = true)
    {
        return CompiledSql::query((string)$className, $this->metadata);
    }
}
