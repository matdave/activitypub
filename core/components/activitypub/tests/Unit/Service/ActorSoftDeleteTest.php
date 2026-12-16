<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Actor as ActorController;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Followers;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Liked;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Controllers\WebFinger\Resource as WebFingerResource;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Processors\Actor\GetList as ActorGetList;
use MatDave\ActivityPub\Processors\Actor\Remove as ActorRemove;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeDelivery;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryCrosspostStore;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The two-phase actor deletion: the soft delete (deletedon + one signed
 * Delete per approved follower through the queue) and the purge that only
 * removes the row once no pending/sending delivery is left.
 */
final class ActorSoftDeleteTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";
    private const BOB = 'https://remote.example/users/bob';
    private const CAROL = 'https://remote.example/users/carol';
    private const DAVE = 'https://remote.example/users/dave';

    private static function service(FakeModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        return $svc;
    }

    private static function actor(FakeModx $modx, array $data = []): FakeActor
    {
        $keys = Keys::generate();
        $actor = new FakeActor($data + [
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
            'createdon' => 100,
        ]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function follower(FakeModx $modx, string $uri, int $approved = 1, int $actorId = 1): FakeFollower
    {
        $row = new FakeFollower([
            'actor' => $actorId,
            'user' => $uri,
            'approved' => $approved,
            'createdon' => 100,
        ]);
        $row->modx = $modx;
        $modx->followers[] = $row;
        return $row;
    }

    /** The queued-delete environment: a real Delivery, the memory queue seam. */
    private function env(array $responses, array $config = []): array
    {
        $log = new RequestLog();
        $modx = new ConditionModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        $actor = self::actor($modx);
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $delivery = new Delivery($modx, Http::client($responses, $log), $config);
        $delivery->setQueue($queue);
        $svc = self::service($modx);
        $svc->setDelivery($delivery);
        $svc->setDeliveryQueue($queue);
        return [$modx, $actor, $svc, $store, $log];
    }

    private static function followerDoc(string $uri, string $inbox): Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $inbox, self::FAKE_PEM));
    }

    private static function expectedDelete(): array
    {
        return [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#deletes/actor/' . md5(self::OWNER),
            'type' => 'Delete',
            'actor' => self::OWNER,
            'object' => self::OWNER,
            'to' => [self::OWNER . '/followers'],
            'cc' => [ActivityBuilder::PUBLIC_AUDIENCE],
        ];
    }

    // --- soft delete ------------------------------------------------------

    public function test_soft_delete_stamps_deletedon_and_keeps_the_row(): void
    {
        [$modx, $actor, $svc] = $this->env([]);

        $result = $svc->deleteActor($actor);

        self::assertTrue($result['ok']);
        self::assertGreaterThan(0, (int)$actor->get('deletedon'));
        self::assertSame(1, $actor->saved);
        self::assertSame([$actor], $modx->actors);
        self::assertTrue($actor->isDeleted());
    }

    public function test_delete_payload_is_the_expected_builder(): void
    {
        [, $actor, $svc] = $this->env([]);

        self::assertSame(self::expectedDelete(), $svc->actorDeletionActivity($actor));
    }

    public function test_soft_delete_enqueues_one_delete_per_approved_follower(): void
    {
        [$modx, $actor, $svc, $store, $log] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            $this->followerDoc(self::CAROL, self::CAROL . '/inbox'),
            new Response(202),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        self::follower($modx, self::CAROL);
        self::follower($modx, self::DAVE, 0);

        $result = $svc->deleteActor($actor);

        self::assertSame(['ok' => true, 'queued' => 2, 'sent' => 2, 'failed' => 0, 'error' => null], $result);
        self::assertCount(2, $store->rows);
        $rows = array_values($store->rows);
        self::assertSame([self::BOB, self::CAROL], array_column($rows, 'recipient'));
        self::assertSame([self::BOB . '/inbox', self::CAROL . '/inbox'], array_column($rows, 'inbox'));
        self::assertSame(['sent', 'sent'], array_column($rows, 'status'));
        self::assertSame(json_encode(self::expectedDelete()), (string)$rows[0]['payload']);
        self::assertSame((string)$rows[0]['payload'], (string)$rows[1]['payload']);
        self::assertCount(2, $log->posts());
        self::assertSame([self::BOB . '/inbox', self::CAROL . '/inbox'], array_map(
            static fn ($request): string => (string)$request->getUri(),
            $log->posts()
        ));
    }

    public function test_unapproved_followers_are_not_enqueued(): void
    {
        [$modx, $actor, $svc, $store, $log] = $this->env([
            $this->followerDoc(self::DAVE, self::DAVE . '/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::DAVE, 0);

        $result = $svc->deleteActor($actor);

        self::assertSame(0, $result['queued']);
        self::assertSame([], $store->rows);
        // the approved-only filter skips the fetch too
        self::assertCount(0, $log->gets());
        self::assertCount(0, $log->posts());
    }

    public function test_an_already_deleted_actor_is_not_federated_again(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([]);
        self::follower($modx, self::BOB);
        $actor->set('deletedon', 123);

        $result = $svc->deleteActor($actor);

        self::assertTrue($result['ok']);
        self::assertTrue($result['already_deleted'] ?? false);
        self::assertSame([], $store->rows);
    }

    // --- the deleted actor is skipped everywhere --------------------------

    public function test_ensure_user_actor_does_not_resurrect_a_deleted_actor(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $modx->users = [Seeds::user(1, 'alice')];
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'alice', 'deletedon' => 123]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $svc = self::service($modx);

        self::assertNull($svc->ensureUserActor(Seeds::user(1, 'alice')));
        self::assertCount(1, $modx->actors);
    }

    public function test_ensure_site_actor_does_not_resurrect_a_deleted_actor(): void
    {
        $modx = new FakeModx([
            'site_url' => Seeds::SITE_URL,
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'Test site',
        ]);
        $modx->users = [Seeds::user(1, 'admin')];
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'test-site', 'deletedon' => 123]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $svc = self::service($modx);

        self::assertNull($svc->ensureSiteActor());
    }

    public function test_resolve_actor_skips_a_deleted_site_actor(): void
    {
        $modx = new FakeModx([
            'site_url' => Seeds::SITE_URL,
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'Test site',
            'activitypub.attribution' => 'site',
        ]);
        $modx->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'test-site', 'deletedon' => 123]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $svc = self::service($modx);

        self::assertNull($svc->resolveActor(2));
    }

    public function test_author_with_fallback_does_not_fall_back_from_a_deleted_author_actor(): void
    {
        $modx = new FakeModx([
            'site_url' => Seeds::SITE_URL,
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'Test site',
            'activitypub.attribution' => 'author_with_fallback',
        ]);
        $modx->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        $author = new FakeActor(['id' => 2, 'user' => 2, 'username' => 'jane', 'deletedon' => 123]);
        $author->modx = $modx;
        $modx->actors[] = $author;
        $site = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'test-site']);
        $site->modx = $modx;
        $modx->actors[] = $site;
        $svc = self::service($modx);

        self::assertNull($svc->resolveActor(2));
    }

    public function test_a_row_without_the_deleted_field_reads_as_not_deleted(): void
    {
        $actor = new FakeActor(['id' => 1]);

        self::assertNull($actor->get('deletedon'));
        self::assertFalse($actor->isDeleted());
    }

    // --- manager delete processor -----------------------------------------

    private static function runProcessor(ConditionModx $modx, string $class, array $props): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    public function test_the_remove_processor_soft_deletes_and_federates(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);

        $response = self::runProcessor($modx, ActorRemove::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertSame(1, count($modx->actors));
        self::assertTrue($actor->isDeleted());
        self::assertCount(1, $store->rows);
        self::assertSame('sent', (string)array_values($store->rows)[0]['status']);
    }

    public function test_the_remove_processor_returns_success_when_a_delete_is_left_for_retry(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(500),
        ]);
        self::follower($modx, self::BOB);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);

        $response = self::runProcessor($modx, ActorRemove::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertTrue($actor->isDeleted());
        self::assertSame('pending', (string)array_values($store->rows)[0]['status']);
    }

    public function test_the_remove_processor_keeps_the_followers_until_the_purge(): void
    {
        [$modx, , , ] = $this->env([]);
        self::follower($modx, self::BOB);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);

        self::runProcessor($modx, ActorRemove::class, ['id' => 1]);

        self::assertCount(1, $modx->followers);
    }

    public function test_pre_upgrade_remove_keeps_the_hard_delete(): void
    {
        [$modx, , , ] = $this->env([]);
        self::follower($modx, self::BOB);
        $modx->connect();
        $modx->pdo->existingColumns = ['id', 'username', 'createdon'];
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);

        $response = self::runProcessor($modx, ActorRemove::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertCount(0, $modx->actors);
        self::assertCount(0, $modx->followers);
    }

    // --- manager grid -----------------------------------------------------

    public function test_the_actor_grid_hides_deleted_actors_by_default(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        self::service($modx);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);
        $active = self::actor($modx, ['id' => 1, 'user' => 1, 'username' => 'alice']);
        $deleted = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'old', 'deletedon' => 123]);

        $body = self::runProcessor($modx, ActorGetList::class, ['start' => 0, 'limit' => 10]);
        self::assertSame(1, $body['total']);
        self::assertSame('alice', $body['results'][0]['username']);

        $body = self::runProcessor($modx, ActorGetList::class, ['start' => 0, 'limit' => 10, 'showdeleted' => 1]);
        self::assertSame(2, $body['total']);
    }

    public function test_the_actor_grid_lists_everything_before_the_column_exists(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        self::service($modx);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);
        self::actor($modx, ['id' => 1, 'user' => 1, 'username' => 'alice']);
        self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'old', 'deletedon' => 123]);
        $modx->connect();
        $modx->pdo->existingColumns = ['id', 'user', 'username', 'createdon'];

        $body = self::runProcessor($modx, ActorGetList::class, ['start' => 0, 'limit' => 10]);

        self::assertSame(2, $body['total']);
    }

    public function test_a_grid_save_cannot_clear_deletedon(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        self::service($modx);
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);
        $actor = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'old', 'deletedon' => 123]);

        $response = self::runProcessor($modx, ActorUpdateFromGrid::class, [
            'data' => json_encode(['id' => 2, 'username' => 'renamed', 'deletedon' => 0]),
        ]);

        self::assertTrue($response['success']);
        self::assertSame(123, (int)$actor->get('deletedon'));
    }

    // --- manager wiring ---------------------------------------------------

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    /** @return array<string, string> the shipped English lexicon */
    private static function lexicon(): array
    {
        $lexiconFile = self::repoRoot() . '/core/components/activitypub/lexicon/en/default.inc.php';
        return (static function () use ($lexiconFile): array {
            require $lexiconFile;
            return $_lang;
        })();
    }

    /** @return array<int, array{0: string}> */
    public static function managerSoftDeleteLexiconProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.actor_pending_deletion',
            'activitypub.actor_removed',
            'activitypub.actor.filter_showdeleted',
            'activitypub.actor.filter_showdeleted_active',
            'activitypub.actor.filter_showdeleted_all',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('managerSoftDeleteLexiconProvider')]
    public function test_the_new_lexicon_key_exists_exactly_once(string $key): void
    {
        $contents = file_get_contents(self::repoRoot() . '/core/components/activitypub/lexicon/en/default.inc.php');

        self::assertSame(1, substr_count($contents, "\$_lang['{$key}']"), $key);
        self::assertArrayHasKey($key, self::lexicon());
    }

    public function test_the_remove_confirmations_describe_the_soft_delete(): void
    {
        $lexicon = self::lexicon();

        foreach (['activitypub.actor_remove_confirm', 'activitypub.actor_remove_multiple_confirm'] as $key) {
            $confirm = $lexicon[$key] ?? '';

            self::assertStringContainsString('marked as deleted', $confirm, $key);
            self::assertStringContainsString('Delete', $confirm, $key);
            self::assertStringContainsString('deliveries', $confirm, $key);
            self::assertStringNotContainsString('followers and activities', $confirm, $key);
        }
    }

    // --- actor document while soft-deleted --------------------------------

    public function test_the_actor_document_is_still_served_while_soft_deleted(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['deletedon' => 123]);
        $controller = new ActorController($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::OWNER))->withAttribute('alias', 'alice');

        $response = $controller->get($request);
        $body = json_decode((string)$response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::OWNER, $body['id']);
        self::assertSame('Person', $body['type']);
        self::assertSame(self::OWNER . '#main-key', $body['publicKey']['id']);
        self::assertSame($actor->get('publickey'), $body['publicKey']['publicKeyPem']);
    }

    public function test_the_public_surfaces_are_unchanged_while_soft_deleted(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        self::actor($modx, ['deletedon' => 123]);
        $activity = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity([
            'id' => 7,
            'action' => 'Create',
            'type' => 'Note',
            'resource' => 42,
            'actor' => 1,
            'public' => 1,
            'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $resource = new FakeResource([
            'id' => 42,
            'pagetitle' => 'Home',
            'published' => 1,
            'deleted' => 0,
        ]);
        $modx->resources[42] = $resource;
        $config = new Configuration(['base_path_manage' => '/activitypub']);

        $outbox = (new Outbox($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))
                ->withAttribute('alias', 'alice')
                ->withQueryParams(['page' => 1])
        );
        $outboxBody = json_decode((string)$outbox->getBody(), true);
        self::assertSame(200, $outbox->getStatusCode());
        self::assertSame(1, $outboxBody['totalItems']);
        self::assertSame(self::OWNER . '/posts/7/activity', $outboxBody['orderedItems'][0]['id']);

        $post = (new Post($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', self::OWNER . '/posts/7'))
                ->withAttribute('alias', 'alice')
                ->withAttribute('id', '7')
                ->withHeader('Accept', 'application/activity+json')
        );
        self::assertSame(200, $post->getStatusCode());
        self::assertSame(self::OWNER . '/posts/7', json_decode((string)$post->getBody(), true)['id']);

        $followers = (new Followers($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', self::OWNER . '/followers'))->withAttribute('alias', 'alice')
        );
        self::assertSame(200, $followers->getStatusCode());
        self::assertSame('OrderedCollection', json_decode((string)$followers->getBody(), true)['type']);

        $liked = (new Liked($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', self::OWNER . '/liked'))->withAttribute('alias', 'alice')
        );
        self::assertSame(200, $liked->getStatusCode());
        self::assertSame('OrderedCollection', json_decode((string)$liked->getBody(), true)['type']);

        $webfinger = (new WebFingerResource($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', Seeds::SITE_URL . 'activitypub/webfinger'))
                ->withQueryParams(['resource' => 'acct:alice@social.mysite.tld'])
        );
        self::assertSame(200, $webfinger->getStatusCode());
        self::assertSame('acct:alice@social.mysite.tld', json_decode((string)$webfinger->getBody(), true)['subject']);
    }

    // --- inbound follow ---------------------------------------------------

    public function test_a_follow_of_a_soft_deleted_actor_stores_nothing(): void
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $log = new RequestLog();
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['deletedon' => 123, 'privatekey' => $aliceKeys['private'], 'publickey' => $aliceKeys['public']]);
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))], $log),
            new \GuzzleHttp\Psr7\HttpFactory(),
        );
        $request = Signature::inboxRequest(
            self::OWNER . '/inbox',
            Seeds::followActivity(self::BOB, self::OWNER),
            self::BOB . '#main-key',
            $bobKeys['private'],
            'alice'
        );

        $response = $inbox->post($request);
        $body = json_decode((string)$response->getBody(), true);

        self::assertFalse($body['success']);
        self::assertCount(0, $modx->followers);
        self::assertCount(0, $log->posts());
        self::assertTrue($actor->isDeleted());
    }

    // --- publish plugin ---------------------------------------------------

    public function test_the_publish_plugin_skips_a_deleted_actor(): void
    {
        $modx = new ConditionModx([
            'site_url' => Seeds::SITE_URL,
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'Test site',
        ]);
        $modx->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        self::actor($modx, ['deletedon' => 123]);
        $svc = self::service($modx);
        $delivery = new \MatDave\ActivityPub\Tests\Support\SeamDelivery($modx);
        $svc->setDelivery($delivery);
        $modx->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'createdby' => 2]);
        $_POST = [];
        try {
            PluginEvent::run($modx, ['resource' => $resource]);
        } finally {
            $_POST = [];
        }

        self::assertCount(0, $modx->activities);
        self::assertSame([], $delivery->deliveries);
    }

    // --- NodeInfo ---------------------------------------------------------

    public function test_nodeinfo_excludes_deleted_actors_from_the_active_counts(): void
    {
        $modx = new NodeInfoSoftDeleteModx([
            'site_url' => Seeds::SITE_URL,
            'site_name' => 'Test site',
            'site_start' => 1,
            'activitypub.nodeName' => 'Test site',
            'activitypub.nodeDescription' => 'A test install',
        ]);
        $modx->counts = [7, 4];
        $deleted = new FakeActor(['id' => 5, 'username' => 'old']);
        $deleted->modx = $modx;
        $deleted->set('deletedon', 123);
        $modx->deletedRows = [$deleted];
        $controller = new \MatDave\ActivityPub\Api\Controllers\NodeInfo\NodeInfo(
            $modx,
            new FakeFactory(),
            new Configuration()
        );

        $controller->get(new ServerRequest('GET', Seeds::SITE_URL . '/nodeinfo/2.0'));

        self::assertSame([5], $modx->queries[0]->wheres[0]['conds']['actor:NOT IN'] ?? null);
    }

    // --- purge ------------------------------------------------------------

    private static function deliveryRow(ConditionModx $modx, int $actorId, string $status): FakeDelivery
    {
        $row = new FakeDelivery([
            'actor' => $actorId,
            'recipient' => self::BOB,
            'inbox' => self::BOB . '/inbox',
            'payload' => '{}',
            'status' => $status,
        ]);
        $row->modx = $modx;
        $modx->deliveries[] = $row;
        return $row;
    }

    public function test_purge_waits_while_a_pending_delivery_exists(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        self::service($modx);
        $actor = self::actor($modx, ['deletedon' => 123]);
        self::deliveryRow($modx, 1, 'pending');

        self::assertSame(0, self::service($modx)->purgeDeletedActors());
        self::assertCount(1, $modx->actors);
    }

    public function test_purge_waits_while_a_sending_delivery_exists(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        self::service($modx);
        $actor = self::actor($modx, ['deletedon' => 123]);
        self::deliveryRow($modx, 1, 'sending');

        self::assertSame(0, self::service($modx)->purgeDeletedActors());
        self::assertCount(1, $modx->actors);
    }

    public function test_purge_removes_the_actor_once_only_sent_and_dead_rows_remain(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        self::service($modx);
        $actor = self::actor($modx, ['deletedon' => 123]);
        self::deliveryRow($modx, 1, 'sent');
        self::deliveryRow($modx, 1, 'dead');
        self::follower($modx, self::BOB);
        $activity = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity(['actor' => 1, 'resource' => 42]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        self::assertSame(1, self::service($modx)->purgeDeletedActors());
        self::assertCount(0, $modx->actors);
        self::assertCount(0, $modx->followers);
        self::assertCount(0, $modx->activities);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'purged 1 soft-deleted actor(s)'));
    }

    public function test_purge_skips_actors_that_are_not_deleted(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        self::service($modx);
        self::actor($modx, ['id' => 1]);
        self::actor($modx, ['id' => 2, 'deletedon' => 123]);

        self::assertSame(1, self::service($modx)->purgeDeletedActors());
        self::assertCount(1, $modx->actors);
        self::assertSame(1, (int)$modx->actors[0]->get('id'));
    }

    // --- CLI helpers ------------------------------------------------------

    public function test_purge_only_parses_as_a_flag(): void
    {
        require_once dirname(__DIR__, 3) . '/cli/deliver.php';

        self::assertTrue(parseOptions(['deliver.php', '--purge-only'])['purge-only']);
        self::assertSame(50, parseOptions(['deliver.php', '--purge-only'])['limit']);
        self::assertSame(10, parseOptions(['deliver.php', '--purge-only', '--limit=10'])['limit']);
        self::assertFalse(parseOptions(['deliver.php'])['purge-only']);
        self::assertFalse(parseOptions(['deliver.php'])['prune-only']);
        self::assertSame(20, parseOptions(['deliver.php'])['crosspost-limit']);
        self::assertSame(5, parseOptions(['deliver.php', '--crosspost-limit=5'])['crosspost-limit']);
    }

    public function test_prune_only_parses_as_a_flag_and_cannot_combine_with_purge_only(): void
    {
        require_once dirname(__DIR__, 3) . '/cli/deliver.php';

        $options = parseOptions(['deliver.php', '--prune-only']);
        self::assertTrue($options['prune-only']);
        self::assertFalse($options['purge-only']);

        $this->expectException(\InvalidArgumentException::class);
        parseOptions(['deliver.php', '--purge-only', '--prune-only']);
    }

    public function test_prune_only_prunes_without_claiming_sending_or_purging(): void
    {
        require_once dirname(__DIR__, 3) . '/cli/deliver.php';

        $modx = Seeds::modx([
            'activitypub.delivery_retention_days' => 1,
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $oldSent = $store->insert(['status' => 'sent', 'createdon' => 0]);
        $pending = $store->insert(['status' => 'pending', 'createdon' => 0, 'nextattempt' => 0]);

        $crosspostStore = new MemoryCrosspostStore();
        $crossposts = new CrosspostQueue($modx, $crosspostStore);
        $oldCrosspostSent = $crosspostStore->insert(['state' => 'sent', 'createdon' => 0, 'target' => 1]);
        $oldCrosspostDead = $crosspostStore->insert(['state' => 'dead', 'createdon' => 0, 'target' => 2]);
        $crosspostPending = $crosspostStore->insert(['state' => 'pending', 'createdon' => 0, 'target' => 3, 'nextattempt' => 0]);

        $summary = pruneQueue($queue, $crossposts);

        self::assertSame(1, $summary['pruned']);
        self::assertSame(2, $summary['crosspost_pruned']);
        self::assertSame(0, $summary['claimed']);
        self::assertSame(0, $summary['sent']);
        self::assertSame(0, $summary['purged']);
        self::assertStringContainsString('pruned=1', summaryLine($summary));
        self::assertStringContainsString('crosspost_pruned=2', summaryLine($summary));
        self::assertArrayNotHasKey($oldSent, $store->rows);
        self::assertArrayHasKey($pending, $store->rows);
        self::assertSame([], $store->claims);
        self::assertArrayNotHasKey($oldCrosspostSent, $crosspostStore->rows);
        self::assertArrayNotHasKey($oldCrosspostDead, $crosspostStore->rows);
        self::assertArrayHasKey($crosspostPending, $crosspostStore->rows);
    }

    public function test_the_summary_line_reports_the_purged_and_pruned_counts(): void
    {
        require_once dirname(__DIR__, 3) . '/cli/deliver.php';

        $line = summaryLine(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'released' => 0, 'purged' => 2, 'pruned' => 3]);
        self::assertSame('ActivityPub deliver: claimed=1 sent=1 failed=0 dead=0 skipped=0 released=0 purged=2 pruned=3 crosspost_claimed=0 crosspost_sent=0 crosspost_failed=0 crosspost_dead=0 crosspost_skipped=0 crosspost_released=0 crosspost_pruned=0', $line);
        $crosspostLine = summaryLine(['crosspost_claimed' => 2, 'crosspost_sent' => 1, 'crosspost_failed' => 1, 'crosspost_dead' => 0, 'crosspost_skipped' => 0, 'crosspost_released' => 3, 'crosspost_pruned' => 4]);
        self::assertStringContainsString('crosspost_claimed=2 crosspost_sent=1 crosspost_failed=1 crosspost_dead=0 crosspost_skipped=0 crosspost_released=3 crosspost_pruned=4', $crosspostLine);
        self::assertSame(0, emptySummary()['claimed']);
        self::assertSame(0, emptySummary()['pruned']);
        self::assertSame(0, emptySummary()['crosspost_pruned']);
        self::assertSame(0, emptySummary()['purged']);
    }

    public function test_the_prune_log_stays_silent_on_an_idle_run(): void
    {
        require_once dirname(__DIR__, 3) . '/cli/deliver.php';

        $modx = Seeds::modx();
        logPruned($modx, 0);
        logCrosspostPruned($modx, 0);
        self::assertSame(0, $modx->logCount(modX::LOG_LEVEL_INFO, 'pruned'));

        logPruned($modx, 3);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'pruned 3 resolved ap_delivery row(s)'));
        logCrosspostPruned($modx, 2);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'pruned 2 resolved ap_crosspost row(s)'));
    }

    // --- schema / map -----------------------------------------------------

    public function test_the_actor_map_carries_deletedon_and_the_moduser_user_aggregate(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Actor::$metaMap;

        self::assertArrayHasKey('deletedon', $map['fields']);
        self::assertNull($map['fields']['deletedon']);
        self::assertSame('timestamp', $map['fieldMeta']['deletedon']['phptype']);
        self::assertTrue($map['fieldMeta']['deletedon']['null']);
        self::assertSame('MODX\\Revolution\\modUser', $map['aggregates']['User']['class']);
    }
}

/**
 * The NodeInfo fake with the deleted-actor probe seeded: the controller reads
 * its ids and appends the NOT IN condition to the active count query.
 */
final class NodeInfoSoftDeleteModx extends FakeModx
{
    public $version = ['full_version' => '3.1.0'];
    public array $counts = [];
    public array $queries = [];
    /** @var object[] the rows the deleted-actor probe returns */
    public array $deletedRows = [];

    public function newQuery($className, $criteria = null, $cacheFlag = true)
    {
        $query = new NodeInfoSoftDeleteQuery($this);
        $this->queries[] = $query;
        return $query;
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true)
    {
        if (is_a((string)$className, Actor::class, true)) {
            return new \ArrayIterator($this->deletedRows);
        }
        return parent::getIterator($className, $criteria, $cacheFlag);
    }

    public function nextCount(): int
    {
        return $this->counts === [] ? 0 : array_shift($this->counts);
    }
}

final class NodeInfoSoftDeleteQuery
{
    public array $wheres = [];
    public $stmt = null;

    public function __construct(private NodeInfoSoftDeleteModx $modx)
    {
    }

    public function where($conditions, $conjunction = 'AND')
    {
        $this->wheres[] = ['conj' => $conjunction, 'conds' => (array)$conditions];
        return $this;
    }

    public function select($columns)
    {
        return $this;
    }

    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        return new NodeInfoSoftDeleteStatement($this->modx->nextCount());
    }
}

final class NodeInfoSoftDeleteStatement
{
    public function __construct(private int $count)
    {
    }

    public function execute(): bool
    {
        return true;
    }

    public function fetchColumn()
    {
        return $this->count;
    }

    public function errorInfo(): array
    {
        return [];
    }
}
