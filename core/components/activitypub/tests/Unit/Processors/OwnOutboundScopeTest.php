<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Processors\Outbound\Announce;
use MatDave\ActivityPub\Processors\Outbound\GetList;
use MatDave\ActivityPub\Processors\Outbound\GetPayload;
use MatDave\ActivityPub\Processors\Outbound\Like;
use MatDave\ActivityPub\Processors\Outbound\Remove;
use MatDave\ActivityPub\Processors\Outbound\RemoveMultiple;
use MatDave\ActivityPub\Processors\Outbound\Undo;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeOutbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use PHPUnit\Framework\TestCase;

/**
 * The Remote tab of My ActivityPub sends own=1 on every outbound request:
 * the list, the payload viewer, Like/Boost, Undo and Remove are then pinned
 * to the caller's own actor, whatever actor or row the request names. A
 * caller without an actor reads and changes nothing. Without own=1 the
 * manager page behaves as before.
 */
final class OwnOutboundScopeTest extends TestCase
{
    /** @var array<int, array{string, int, string}> the service calls, as [method, actor id, object] */
    private array $sent = [];

    private function env(bool $withActor = true): ConditionModx
    {
        $m = new ConditionModx();
        $class = RecordingOutboundService::class;
        $svc = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        $m->services->items['activitypub'] = $svc;
        $m->user = new FakeUser(['id' => 7, 'username' => 'bob']);
        $m->joinResolvers[Outbound::class . '|Actor'] = static function ($row) use ($m) {
            foreach ($m->actors as $actor) {
                if ((int)$actor->get('id') === (int)$row->get('actor')) {
                    return $actor;
                }
            }
            return null;
        };

        $site = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'site']);
        $site->modx = $m;
        $m->actors[] = $site;
        if ($withActor) {
            $own = new FakeActor(['id' => 2, 'user' => 7, 'username' => 'bob']);
            $own->modx = $m;
            $m->actors[] = $own;
        }
        foreach ([[1, 1, 'https://remote.example/p/site'], [2, 2, 'https://remote.example/p/bob']] as [$id, $actor, $object]) {
            $row = new FakeOutbound(['id' => $id, 'actor' => $actor, 'type' => 'Like', 'object' => $object, 'payload' => '{"type":"Like"}', 'createdon' => 100 + $id]);
            $row->modx = $m;
            $m->outbounds[] = $row;
        }
        return $m;
    }

    private function call(string $class, ConditionModx $m, array $props): array
    {
        $m->error->reset();
        $response = $class::getInstance($m, $class, $props)->run()->response;
        $this->sent = $m->services->items['activitypub']->sent;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    /** @return int[] the ids of the listed rows */
    private function listed(ConditionModx $m, array $props): array
    {
        $body = $this->call(GetList::class, $m, $props + ['start' => 0, 'limit' => 10]);
        return array_map(static fn ($r) => (int)$r['id'], $body['results'] ?? []);
    }

    public function test_the_own_list_shows_only_the_callers_actor(): void
    {
        $m = $this->env();
        self::assertSame([2], $this->listed($m, ['own' => 1]));
        self::assertSame([2], $this->listed($m, ['own' => 1, 'actor' => 1]), 'own mode ignores the requested actor');
        self::assertCount(2, $this->listed($m, []), 'the manager page still lists every actor');
    }

    public function test_a_caller_without_an_actor_lists_nothing(): void
    {
        self::assertSame([], $this->listed($this->env(false), ['own' => 1]));
    }

    public function test_the_own_payload_viewer_reads_only_own_rows(): void
    {
        $m = $this->env();
        self::assertTrue($this->call(GetPayload::class, $m, ['id' => 2, 'own' => 1])['success']);
        $other = $this->call(GetPayload::class, $m, ['id' => 1, 'own' => 1]);
        self::assertFalse($other['success']);
        self::assertArrayNotHasKey('payload_raw', $other['object'] ?? []);
        self::assertTrue($this->call(GetPayload::class, $m, ['id' => 1])['success']);
    }

    public function test_own_likes_and_boosts_always_use_the_callers_actor(): void
    {
        $m = $this->env();
        $this->call(Like::class, $m, ['own' => 1, 'actor' => 1, 'object' => 'https://remote.example/p/9']);
        $this->call(Announce::class, $m, ['own' => 1, 'actor' => '', 'object' => 'https://remote.example/p/9']);
        self::assertSame([['Like', 2, 'https://remote.example/p/9'], ['Announce', 2, 'https://remote.example/p/9']], $this->sent);

        $none = $this->env(false);
        self::assertFalse($this->call(Like::class, $none, ['own' => 1, 'actor' => 1, 'object' => 'https://remote.example/p/9'])['success']);
        self::assertSame([], $this->sent);
    }

    public function test_own_undo_and_remove_refuse_other_actors_rows(): void
    {
        $m = $this->env();
        self::assertFalse($this->call(Undo::class, $m, ['own' => 1, 'id' => 1])['success']);
        self::assertSame([], $this->sent);
        self::assertTrue($this->call(Undo::class, $m, ['own' => 1, 'id' => 2])['success']);
        self::assertSame([['Undo', 2, 'https://remote.example/p/bob']], $this->sent);

        self::assertFalse($this->call(Remove::class, $m, ['own' => 1, 'id' => 1])['success']);
        self::assertFalse($this->call(RemoveMultiple::class, $m, ['own' => 1, 'outbounds' => '2,1'])['success']);
        self::assertSame([1], array_map(static fn ($r) => (int)$r->get('id'), array_values($m->outbounds)));
    }
}

/** Records the outbound sends instead of federating them. */
final class RecordingOutboundService extends Service
{
        /** @var array<int, array{string, int, string}> */
        public array $sent = [];

        public function sendLike(Actor $actor, string $objectUrl): array
        {
            $this->sent[] = ['Like', (int)$actor->get('id'), $objectUrl];
            return ['ok' => true];
        }

        public function sendAnnounce(Actor $actor, string $objectUrl): array
        {
            $this->sent[] = ['Announce', (int)$actor->get('id'), $objectUrl];
            return ['ok' => true];
        }

        public function sendUndo(Actor $actor, string $type, string $objectUrl): array
        {
            $this->sent[] = ['Undo', (int)$actor->get('id'), $objectUrl];
            return ['ok' => true];
        }
}
