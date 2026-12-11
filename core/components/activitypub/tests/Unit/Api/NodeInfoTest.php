<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\NodeInfo\NodeInfo;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The NodeInfo active-actor counts: the prepared statement is executed
 * through the value prepare() returns, never through the query's stmt
 * property, a failed execute logs the driver detail and a failed prepare
 * logs its own error, both reading as zero.
 */
final class NodeInfoTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';

    private static function modx(array $counts = [7, 4]): NodeInfoModx
    {
        $modx = new NodeInfoModx([
            'site_url' => self::SITE,
            'site_name' => 'Test site',
            'site_start' => 1,
            'activitypub.nodeName' => 'Test site',
            'activitypub.nodeDescription' => 'A test install',
        ]);
        $modx->counts = $counts;
        return $modx;
    }

    private static function body(NodeInfoModx $modx): array
    {
        $controller = new NodeInfo($modx, new FakeFactory(), new Configuration());
        $response = $controller->get(new ServerRequest('GET', self::SITE . '/nodeinfo/2.0'));
        return json_decode((string)$response->getBody(), true);
    }

    public function test_the_active_actor_counts_are_read_from_the_statement_prepare_returns(): void
    {
        $modx = self::modx([7, 4]);

        $body = self::body($modx);

        self::assertSame(7, $body['usage']['users']['activeMonth']);
        self::assertSame(4, $body['usage']['users']['activeHalfyear']);
        self::assertCount(2, $modx->queries);
        self::assertNull($modx->queries[0]->stmt, 'the counts must not depend on the stmt property');
        self::assertSame('COUNT(DISTINCT actor)', $modx->queries[0]->selected);
    }

    public function test_zero_active_actors_read_as_zero_without_an_error(): void
    {
        $modx = self::modx([0, 0]);

        $body = self::body($modx);

        self::assertSame(0, $body['usage']['users']['activeMonth']);
        self::assertSame(0, $body['usage']['users']['activeHalfyear']);
        self::assertSame([], $modx->logsAt(modX::LOG_LEVEL_ERROR));
    }

    public function test_a_failed_execute_logs_the_error_detail_and_reads_as_zero(): void
    {
        $modx = self::modx([7, 4]);
        $modx->executeFails = true;

        $body = self::body($modx);

        self::assertSame(0, $body['usage']['users']['activeMonth']);
        self::assertSame(0, $body['usage']['users']['activeHalfyear']);
        $errors = $modx->logsAt(modX::LOG_LEVEL_ERROR);
        self::assertCount(2, $errors);
        self::assertStringContainsString('unable to execute the active actor count query', $errors[0][1]);
        self::assertStringContainsString('HY000', $errors[0][1]);
        self::assertStringContainsString('database is locked', $errors[0][1]);
    }

    public function test_a_failed_prepare_logs_and_reads_as_zero(): void
    {
        $modx = self::modx([7, 4]);
        $modx->prepareFails = true;

        $body = self::body($modx);

        self::assertSame(0, $body['usage']['users']['activeMonth']);
        self::assertSame(0, $body['usage']['users']['activeHalfyear']);
        $errors = $modx->logsAt(modX::LOG_LEVEL_ERROR);
        self::assertCount(2, $errors);
        self::assertStringContainsString('unable to prepare the active actor count query', $errors[0][1]);
    }
}

/**
 * The fake install of the NodeInfo endpoint: the version stamp and the
 * queued counts of the prepared statements.
 */
final class NodeInfoModx extends FakeModx
{
    public $version = ['full_version' => '3.1.0'];

    /** @var int[] the count of each successive prepared statement */
    public array $counts = [];

    public bool $executeFails = false;

    public bool $prepareFails = false;

    public array $errorInfo = ['HY000', 1, 'database is locked'];

    /** @var NodeInfoCountQuery[] every newQuery() call, in order */
    public array $queries = [];

    public function newQuery($className, $criteria = null, $cacheFlag = true)
    {
        $query = new NodeInfoCountQuery($this);
        $this->queries[] = $query;
        return $query;
    }

    public function nextCount(): int
    {
        return $this->counts === [] ? 0 : array_shift($this->counts);
    }
}

/**
 * The count query the controller builds: where()/select() are recorded and
 * prepare() hands back the statement, like xPDOQuery::prepare().
 */
final class NodeInfoCountQuery
{
    public array $wheres = [];

    public $selected = null;

    /** Deliberately never assigned by prepare(): the return value is the contract. */
    public $stmt = null;

    public function __construct(private NodeInfoModx $modx)
    {
    }

    public function where($conditions, $conjunction = 'AND')
    {
        $this->wheres[] = ['conj' => $conjunction, 'conds' => (array)$conditions];
        return $this;
    }

    public function select($columns)
    {
        $this->selected = $columns;
        return $this;
    }

    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        if ($this->modx->prepareFails) {
            return null;
        }
        return new NodeInfoCountStatement(
            $this->modx->nextCount(),
            $this->modx->executeFails,
            $this->modx->errorInfo,
        );
    }
}

/**
 * The statement of the count query: one scalar count, or a failed execute.
 */
final class NodeInfoCountStatement
{
    public function __construct(
        private int $count,
        private bool $executeFails,
        private array $errorInfo,
    ) {
    }

    public function execute(): bool
    {
        return !$this->executeFails;
    }

    public function fetchColumn()
    {
        return $this->count;
    }

    public function errorInfo(): array
    {
        return $this->errorInfo;
    }
}
