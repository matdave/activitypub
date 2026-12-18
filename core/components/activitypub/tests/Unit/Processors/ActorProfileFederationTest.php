<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Processors\Account\UpdateActor;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * A profile edit federates an Update{Person} to the approved followers, the
 * same document and queue path a rename uses. Only a change of one of the
 * document fields counts: a no-op save, an owner reassignment or an ignored
 * username attempt sends nothing, and a soft-deleted actor publishes nothing.
 */
final class ActorProfileFederationTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const BOB = 'https://remote.example/users/bob';
    private const CAROL = 'https://remote.example/users/carol';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    /**
     * @return array{0: ConditionModx, 1: FakeActor, 2: Service, 3: MemoryDeliveryQueueStore, 4: RequestLog}
     */
    private function env(array $responses): array
    {
        $log = new RequestLog();
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        $modx->user = Seeds::user(1, 'alice');

        $keys = Keys::generate();
        $actor = new FakeActor([
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'type' => 'Person',
            'fullname' => 'Alice',
            'profile' => '~alice',
            'icon' => 'alice.png',
            'manuallyApprovesFollowers' => 0,
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
            'createdon' => 100,
        ]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;

        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $delivery = new Delivery($modx, Http::client($responses, $log));
        $delivery->setQueue($queue);
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery($delivery);
        $svc->setDeliveryQueue($queue);
        $modx->services->items['activitypub'] = $svc;

        return [$modx, $actor, $svc, $store, $log];
    }

    private static function follower(ConditionModx $modx, string $uri, int $approved = 1): void
    {
        $row = new FakeFollower(['actor' => 1, 'user' => $uri, 'approved' => $approved, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
    }

    private static function followerDoc(string $uri, string $inbox, ?string $sharedInbox = null): Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $inbox, self::FAKE_PEM, $sharedInbox));
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    private static function runUpdateFromGrid(ConditionModx $modx, array $row): array
    {
        return self::runProcessor($modx, ActorUpdateFromGrid::class, ['data' => json_encode($row)]);
    }

    private static function queuedPayload(MemoryDeliveryQueueStore $store): array
    {
        return json_decode((string)array_values($store->rows)[0]['payload'], true);
    }

    public function test_a_profile_update_federates_one_update_per_approved_follower(): void
    {
        [$modx, $actor, $svc, $store, $log] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            $this->followerDoc(self::CAROL, self::CAROL . '/inbox'),
            new Response(202),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        self::follower($modx, self::CAROL);

        $response = self::runProcessor($modx, UpdateActor::class, ['fullname' => 'Alice New']);

        self::assertTrue($response['success']);
        self::assertCount(2, $store->rows);
        self::assertSame([self::BOB, self::CAROL], array_column(array_values($store->rows), 'recipient'));
        self::assertCount(2, $log->posts());
        self::assertSame($svc->actorUpdateActivity($actor), self::queuedPayload($store));
        self::assertSame('Alice New', self::queuedPayload($store)['object']['name']);
        self::assertSame([self::OWNER . '/followers'], self::queuedPayload($store)['to']);
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], self::queuedPayload($store)['cc']);
    }

    public function test_a_shared_inbox_receives_one_update_only(): void
    {
        [$modx, , , $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox', 'https://remote.example/inbox'),
            $this->followerDoc(self::CAROL, self::CAROL . '/inbox', 'https://remote.example/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        self::follower($modx, self::CAROL);

        $response = self::runProcessor($modx, UpdateActor::class, ['fullname' => 'Alice New']);

        self::assertTrue($response['success']);
        self::assertCount(1, $store->rows);
        self::assertSame('https://remote.example/inbox', array_values($store->rows)[0]['inbox']);
    }

    public function test_no_approved_followers_sends_nothing(): void
    {
        [$modx, , , $store, $log] = $this->env([]);
        self::follower($modx, self::BOB, 0);

        $response = self::runProcessor($modx, UpdateActor::class, ['fullname' => 'Alice New']);

        self::assertTrue($response['success']);
        self::assertSame([], $store->rows);
        self::assertCount(0, $log->posts());
        self::assertSame([], $log->gets());
    }

    public function test_a_no_op_save_sends_nothing(): void
    {
        [$modx, , , $store, $log] = $this->env([]);
        self::follower($modx, self::BOB);

        $response = self::runProcessor($modx, UpdateActor::class, [
            'type' => 'Person',
            'fullname' => 'Alice',
            'profile' => '~alice',
            'icon' => 'alice.png',
            'manuallyApprovesFollowers' => 0,
        ]);

        self::assertTrue($response['success']);
        self::assertSame([], $store->rows);
        self::assertCount(0, $log->posts());
        self::assertSame([], $log->gets());
    }

    public function test_one_field_change_federates_and_clearing_the_profile_drops_the_url(): void
    {
        [$modx, , , $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);

        $response = self::runProcessor($modx, UpdateActor::class, ['profile' => '', 'icon' => 'new.png']);

        self::assertTrue($response['success']);
        self::assertCount(1, $store->rows);
        $payload = self::queuedPayload($store);
        self::assertArrayNotHasKey('url', $payload['object']);
        self::assertStringEndsWith('new.png', $payload['object']['icon']['url']);
    }

    public function test_a_soft_deleted_actor_is_not_federated(): void
    {
        [$modx, $actor, , $store] = $this->env([]);
        $actor->set('deletedon', 1700000000);
        self::follower($modx, self::BOB);

        $response = self::runProcessor($modx, UpdateActor::class, ['fullname' => 'Alice New']);

        self::assertFalse($response['success']);
        self::assertSame('Alice', $actor->get('fullname'));
        self::assertSame([], $store->rows);
    }

    public function test_an_invalid_type_is_not_federated(): void
    {
        [$modx, $actor, , $store] = $this->env([]);
        self::follower($modx, self::BOB);

        $response = self::runProcessor($modx, UpdateActor::class, ['type' => 'Banana']);

        self::assertFalse($response['success']);
        self::assertSame('Person', $actor->get('type'));
        self::assertSame([], $store->rows);
    }

    public function test_a_failed_delivery_keeps_the_save_and_logs_a_warning(): void
    {
        [$modx, $actor, , $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(500),
        ]);
        self::follower($modx, self::BOB);

        $response = self::runProcessor($modx, UpdateActor::class, ['fullname' => 'Alice New']);

        self::assertTrue($response['success']);
        self::assertSame('Alice New', $actor->get('fullname'));
        self::assertSame('pending', (string)array_values($store->rows)[0]['status']);
        self::assertNotSame([], array_filter(
            $modx->logs,
            static fn (array $entry): bool => $entry[0] === modX::LOG_LEVEL_WARN
                && str_contains($entry[1], 'Update(s) of the edited actor 1')
        ));
    }

    // --- the admin actor save ----------------------------------------------

    public function test_the_admin_grid_update_federates_a_profile_change(): void
    {
        [$modx, , , $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);

        $response = self::runUpdateFromGrid($modx, ['id' => 1, 'fullname' => 'Alice Admin']);

        self::assertTrue($response['success']);
        self::assertCount(1, $store->rows);
        self::assertSame('Alice Admin', self::queuedPayload($store)['object']['name']);
    }

    public function test_the_admin_grid_update_does_not_federate_an_owner_only_change(): void
    {
        [$modx, , , $store, $log] = $this->env([]);
        self::follower($modx, self::BOB);

        $response = self::runUpdateFromGrid($modx, ['id' => 1, 'user' => 2]);

        self::assertTrue($response['success']);
        self::assertSame([], $store->rows);
        self::assertCount(0, $log->posts());
    }

    public function test_the_admin_grid_update_does_not_federate_an_ignored_username(): void
    {
        [$modx, $actor, , $store] = $this->env([]);
        self::follower($modx, self::BOB);

        $response = self::runUpdateFromGrid($modx, ['id' => 1, 'username' => 'hacked']);

        self::assertTrue($response['success']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $store->rows);
    }

    public function test_the_admin_grid_update_does_not_federate_a_no_op(): void
    {
        [$modx, , , $store] = $this->env([]);
        self::follower($modx, self::BOB);

        $response = self::runUpdateFromGrid($modx, [
            'id' => 1,
            'type' => 'Person',
            'fullname' => 'Alice',
            'profile' => '~alice',
            'icon' => 'alice.png',
            'manuallyApprovesFollowers' => 0,
        ]);

        self::assertTrue($response['success']);
        self::assertSame([], $store->rows);
    }

    public function test_the_admin_grid_update_skips_a_soft_deleted_actor(): void
    {
        [$modx, $actor, , $store] = $this->env([]);
        $actor->set('deletedon', 1700000000);
        self::follower($modx, self::BOB);

        $response = self::runUpdateFromGrid($modx, ['id' => 1, 'fullname' => 'Alice Admin']);

        self::assertTrue($response['success']);
        self::assertSame([], $store->rows);
    }
}
