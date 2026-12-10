<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Activity\Remove as ActivityRemove;
use MatDave\ActivityPub\Processors\Activity\RemoveMultiple as ActivityRemoveMultiple;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Inbound\Remove as InboundRemove;
use MatDave\ActivityPub\Processors\Inbound\RemoveMultiple as InboundRemoveMultiple;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use PHPUnit\Framework\TestCase;

/** A plain actor row of this harness. */
class FakeActorAlias extends \MatDave\ActivityPub\Tests\Support\Fakes\FakeActor
{
}

/**
 * The inbound and activity removal over the real MODX 3 base classes: the
 * inbound list (joined resource title, the payload staying out of the
 * grid), the inbound remove and remove-multiple, the activity list (joined
 * actor username) and its remove and remove-multiple.
 *
 * Port of tests/ap_phase5a_test.php sections 9-11 — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 */
final class RemovalTest extends TestCase
{
    private static ConditionModx $modx;

    private static function env(): ConditionModx
    {
        $m = new ConditionModx();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        $m->services->items['activitypub'] = $svc;

        $byId = static function (array $rows) {
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row->get('id')] = $row;
            }
            return $map;
        };
        $m->joinResolvers[Activity::class . '|Actor'] = static fn ($row) => $byId($m->actors)[(int)$row->get('actor')] ?? null;
        $m->joinResolvers[Activity::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
        $m->joinResolvers[Inbound::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;

        $m->user = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeUser(['id' => 1, 'username' => 'manager']);
        return self::$modx = $m;
    }

    private static function runP(string $class, ConditionModx $m, array $props = []): array|string
    {
        $m->error->reset();
        return $class::getInstance($m, $class, $props)->run()->response;
    }

    private static function runList(string $class, ConditionModx $m, array $props = []): array
    {
        $response = self::runP($class, $m, $props);
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function addInbound(ConditionModx $m, array $data): FakeInbound
    {
        $inbound = new FakeInbound($data);
        $inbound->modx = $m;
        if ($inbound->get('id') === null) {
            $inbound->set('id', count($m->inbounds) + 1);
        }
        $m->inbounds[] = $inbound;
        return $inbound;
    }

    private static function addActivity(ConditionModx $m, array $data): FakeActivity
    {
        $activity = new FakeActivity($data);
        $activity->modx = $m;
        if ($activity->get('id') === null) {
            $activity->set('id', count($m->activities) + 1);
        }
        $m->activities[] = $activity;
        return $activity;
    }

    private static function addActor(ConditionModx $m, array $data): FakeActorAlias
    {
        $actor = new FakeActorAlias($data);
        $actor->modx = $m;
        $m->actors[] = $actor;
        return $actor;
    }

    private static function assertNoSecrets(array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['privatekey', 'actor_privatekey', 'payload', 'user_password'] as $sensitive) {
                self::assertArrayNotHasKey($sensitive, $row);
            }
        }
    }

    // --- 9. inbound list ----------------------------------------------------

    private static function inboundEnv(): ConditionModx
    {
        $m = self::env();
        $m->resources[42] = new FakeResource(['id' => 42, 'pagetitle' => 'Home', 'content' => 'CONTENT']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'target' => 'https://social.mysite.tld/posts/7', 'resource' => 42, 'payload' => 'RAW-LIKE-JSON', 'createdon' => 100]);
        self::addInbound($m, ['actor' => 'https://remote.example/carol', 'type' => 'Follow', 'target' => null, 'resource' => null, 'payload' => 'RAW-FOLLOW-JSON', 'createdon' => 200]);
        return $m;
    }

    /** 9a newest first */
    public function test_inbound_list_newest_first(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('https://remote.example/carol', $body['results'][0]['actor']);
    }

    /** 9b resolved resource title */
    public function test_inbound_list_resolved_resource_title(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('Home', $body['results'][1]['resource_pagetitle']);
    }

    /** 9c payload stays out of the grid */
    public function test_inbound_list_payload_stays_out_of_the_grid(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame([false, false], array_map(fn ($r) => isset($r['payload']), $body['results']));
    }

    /** 9d rows carry the grid columns */
    public function test_inbound_list_rows_carry_the_grid_columns(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        $required = ['id', 'actor', 'type', 'target', 'resource', 'createdon', 'resource_pagetitle'];
        self::assertSame(count($required), count(array_intersect($required, array_keys($body['results'][1]))));
    }

    /** 9e type filter */
    public function test_inbound_list_type_filter(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'type' => 'Like']);
        self::assertSame(['Like'], array_map(fn ($r) => $r['type'], $body['results']));
    }

    /** 9f search hits the target */
    public function test_inbound_list_search_hits_the_target(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'posts/7']);
        self::assertSame(['https://remote.example/bob'], array_map(fn ($r) => $r['actor'], $body['results']));
    }

    /** 9g search hits the actor */
    public function test_inbound_list_search_hits_the_actor(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'carol']);
        self::assertSame(1, count($body['results']));
    }

    /** 9h resource filter */
    public function test_inbound_list_resource_filter(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'resource' => 42]);
        self::assertSame([42], array_map(fn ($r) => (int)$r['resource'], $body['results']));
    }

    /** 9i inbound list carries no secrets */
    public function test_inbound_list_carries_no_secrets(): void
    {
        $m = self::inboundEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'resource' => 42]);
        self::assertNoSecrets($body['results']);
    }

    // --- 10. inbound remove --------------------------------------------------

    private static function inboundRemoveEnv(): ConditionModx
    {
        $m = self::env();
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like']);
        self::addInbound($m, ['actor' => 'https://remote.example/carol', 'type' => 'Follow']);
        return $m;
    }

    /** 10a remove succeeds */
    public function test_inbound_remove_succeeds(): void
    {
        $m = self::inboundRemoveEnv();
        self::assertTrue(self::runP(InboundRemove::class, $m, ['id' => 1])['success']);
    }

    /** 10b one inbound left */
    public function test_inbound_remove_one_inbound_left(): void
    {
        $m = self::inboundRemoveEnv();
        self::runP(InboundRemove::class, $m, ['id' => 1]);
        self::assertSame(1, count($m->inbounds));
    }

    /** 10c unknown inbound fails */
    public function test_inbound_remove_unknown_inbound_fails(): void
    {
        $m = self::inboundRemoveEnv();
        self::runP(InboundRemove::class, $m, ['id' => 1]);
        self::assertFalse(self::runP(InboundRemove::class, $m, ['id' => 999])['success']);
    }

    /** 10d remove multiple succeeds */
    public function test_inbound_remove_multiple_succeeds(): void
    {
        $m = self::inboundRemoveEnv();
        self::runP(InboundRemove::class, $m, ['id' => 1]);
        self::assertTrue(self::runP(InboundRemoveMultiple::class, $m, ['inbounds' => '2'])['success']);
    }

    /** 10e remove multiple empties the inbounds */
    public function test_inbound_remove_multiple_empties_the_inbounds(): void
    {
        $m = self::inboundRemoveEnv();
        self::runP(InboundRemove::class, $m, ['id' => 1]);
        self::runP(InboundRemoveMultiple::class, $m, ['inbounds' => '2']);
        self::assertSame(0, count($m->inbounds));
    }

    /** 10f a missing id fails */
    public function test_inbound_remove_multiple_a_missing_id_fails(): void
    {
        $m = self::inboundRemoveEnv();
        self::runP(InboundRemove::class, $m, ['id' => 1]);
        self::runP(InboundRemoveMultiple::class, $m, ['inbounds' => '2']);
        self::assertFalse(self::runP(InboundRemoveMultiple::class, $m, ['inbounds' => '9'])['success']);
    }

    /** 10g no ids fails */
    public function test_inbound_remove_multiple_no_ids_fails(): void
    {
        $m = self::inboundRemoveEnv();
        self::assertFalse(self::runP(InboundRemoveMultiple::class, $m, [])['success']);
    }

    // --- 11. activity remove --------------------------------------------------

    private static function activityRemoveEnv(): ConditionModx
    {
        $m = self::env();
        self::addActor($m, ['id' => 1, 'user' => 1, 'username' => 'site-admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActivity($m, ['actor' => 1, 'resource' => 42, 'createdon' => 10]);
        self::addActivity($m, ['actor' => 1, 'resource' => 43, 'createdon' => 20]);
        return $m;
    }

    /** 11a the activity list still works */
    public function test_the_activity_list_still_works(): void
    {
        $m = self::activityRemoveEnv();
        $body = self::runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame(2, $body['total']);
    }

    /** 11b the actor username is joined */
    public function test_the_activity_list_actor_username_is_joined(): void
    {
        $m = self::activityRemoveEnv();
        $body = self::runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('site-admin', $body['results'][0]['actor_username']);
    }

    /** 11c activity list carries no secrets */
    public function test_the_activity_list_carries_no_secrets(): void
    {
        $m = self::activityRemoveEnv();
        $body = self::runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertNoSecrets($body['results']);
    }

    /** 11d remove succeeds */
    public function test_activity_remove_succeeds(): void
    {
        $m = self::activityRemoveEnv();
        self::assertTrue(self::runP(ActivityRemove::class, $m, ['id' => 1])['success']);
    }

    /** 11e one activity left */
    public function test_activity_remove_one_activity_left(): void
    {
        $m = self::activityRemoveEnv();
        self::runP(ActivityRemove::class, $m, ['id' => 1]);
        self::assertSame(1, count($m->activities));
    }

    /** 11f unknown activity fails */
    public function test_activity_remove_unknown_activity_fails(): void
    {
        $m = self::activityRemoveEnv();
        self::runP(ActivityRemove::class, $m, ['id' => 1]);
        self::assertFalse(self::runP(ActivityRemove::class, $m, ['id' => 999])['success']);
    }

    /** 11g remove multiple succeeds */
    public function test_activity_remove_multiple_succeeds(): void
    {
        $m = self::activityRemoveEnv();
        self::runP(ActivityRemove::class, $m, ['id' => 1]);
        self::assertTrue(self::runP(ActivityRemoveMultiple::class, $m, ['activities' => '2'])['success']);
    }

    /** 11h remove multiple empties the activities */
    public function test_activity_remove_multiple_empties_the_activities(): void
    {
        $m = self::activityRemoveEnv();
        self::runP(ActivityRemove::class, $m, ['id' => 1]);
        self::runP(ActivityRemoveMultiple::class, $m, ['activities' => '2']);
        self::assertSame(0, count($m->activities));
    }

    /** 11i a missing id fails */
    public function test_activity_remove_multiple_a_missing_id_fails(): void
    {
        $m = self::activityRemoveEnv();
        self::runP(ActivityRemove::class, $m, ['id' => 1]);
        self::runP(ActivityRemoveMultiple::class, $m, ['activities' => '2']);
        self::assertFalse(self::runP(ActivityRemoveMultiple::class, $m, ['activities' => '9'])['success']);
    }

    /** 11j no ids fails */
    public function test_activity_remove_multiple_no_ids_fails(): void
    {
        $m = self::activityRemoveEnv();
        self::assertFalse(self::runP(ActivityRemoveMultiple::class, $m, [])['success']);
    }
}
