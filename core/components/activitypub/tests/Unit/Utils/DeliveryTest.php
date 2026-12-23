<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The delivery pipeline: deliverToInbox signs and MessageVerifier verifies
 * the round trip, deliver() fans out over follower/shared inboxes (budget,
 * failures, no-HTTP edges, impossible keys), Service::deliverActivity
 * delegates and caches the Delivery, and the plugin seam attaches the
 * delivery after the row is saved (with the crash-tolerant save and a real
 * end-to-end publish).
 *
 * Port of the delivery sections of tests/ap_phase3b_test.php (1, 15-23) —
 * one test method per old check(), the old label (1, 15, ...) named in a
 * comment on the matching assertion. Byte-exact JSON stays byte-exact:
 * assertSame over the decoded body, never a canonicalizing json assertion.
 */
final class DeliveryTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';
    /** A PEM a delivery never verifies: only the POST shape is asserted. */
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    private static function service(FakeModx $modx, string $class = Service::class): Service
    {
        $svc = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        return $svc;
    }

    private static function deliveryEnv(array $responses, array $keys, array $config = [], bool $withMiddleware = false): array
    {
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $keys, 'alice', 1);
        $modx->actors[] = $actor;
        $delivery = new Delivery($modx, Http::client($responses, $log, $withMiddleware), $config);
        return [$modx, $actor, $delivery, $log];
    }

    /** A stored approved follower row, as the delivery audience reads it. */
    private static function addFollowerRow(FakeModx $modx, int $actorId, string $user): FakeFollower
    {
        $row = new FakeFollower(['actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $row->save();
        return $row;
    }

    /** The unsaved activity row the delivery builds its document from. */
    private static function activityRow(FakeModx $modx, array $data = []): FakeActivity
    {
        $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        return $row;
    }

    /** The publish-plugin environment of the seam block (old freshModx()). */
    private static function freshModx(string $serviceClass = Service::class): FakeModx
    {
        $modx = Seeds::modx([
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'Test Site',
        ]);
        $modx->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        $modx->event->name = 'OnDocFormSave';
        $_POST = [];
        $modx->services->items['activitypub'] = self::service($modx, $serviceClass);
        return $modx;
    }

    /** The Create publish over the recording service. @return array{0: FakeModx, 1: RecordingService, 2: FakeResource} */
    private static function createdPublishEnv(string $serviceClass = RecordingService::class): array
    {
        $modx = self::freshModx($serviceClass);
        $recording = $modx->services->items['activitypub'];
        $resource = Seeds::resource(['pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000, 'editedon' => 2000]);
        PluginEvent::run($modx, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        return [$modx, $recording, $resource];
    }

    /** The Create -> Update -> Delete publish sequence over one resource. */
    private static function publishSequenceEnv(string $serviceClass = RecordingService::class): array
    {
        [$modx, $recording, $resource] = self::createdPublishEnv($serviceClass);
        PluginEvent::run($modx, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $modx->event->name = 'OnDocFormDelete';
        PluginEvent::run($modx, ['id' => 42, 'resource' => $resource]);
        return [$modx, $recording, $resource];
    }

    // --- 1. round-trip: deliverToInbox signs, MessageVerifier verifies ---

    /** 1 */
    public function test_deliver_to_inbox_result_shape(): void
    {
        $aliceKeys = Keys::generate();
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $aliceKeys, 'alice', 1);
        $modx->actors[] = $actor;
        $delivery = new Delivery($modx, Http::client([new Response(202)], $log));
        $doc = [
            '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '/posts/7/activity',
            'type' => 'Create',
            'actor' => self::OWNER,
            'to' => [self::PUBLIC_AUDIENCE],
        ];
        $result = $delivery->deliverToInbox('https://remote.example/inbox', $doc, $actor);
        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
    }

    /** 1 */
    public function test_deliver_to_inbox_method_and_uri(): void
    {
        [$signed] = $this->signedRoundTrip();
        self::assertSame(['POST', 'https://remote.example/inbox'], [$signed->getMethod(), (string)$signed->getUri()]);
    }

    /** 1 */
    public function test_deliver_to_inbox_content_type(): void
    {
        [$signed] = $this->signedRoundTrip();
        self::assertSame('application/activity+json', $signed->getHeaderLine('content-type'));
    }

    /** 1 */
    public function test_deliver_to_inbox_digest_matches_body(): void
    {
        [$signed] = $this->signedRoundTrip();
        self::assertSame(
            base64_encode(hash('sha256', (string)$signed->getBody(), true)),
            substr($signed->getHeaderLine('digest'), 8),
        );
    }

    /** 1 */
    public function test_deliver_to_inbox_signed_headers(): void
    {
        [$signed] = $this->signedRoundTrip();
        preg_match_all('/([\w]+)="([^"]+)"/', $signed->getHeaderLine('signature'), $m, \PREG_PATTERN_ORDER);
        $sigParts = array_combine($m[1], $m[2]);
        self::assertSame(
            ['(request-target)', 'host', 'date', 'digest', 'content-type'],
            explode(' ', $sigParts['headers'] ?? ''),
        );
    }

    /** 1 */
    public function test_deliver_to_inbox_key_id(): void
    {
        [$signed] = $this->signedRoundTrip();
        preg_match_all('/([\w]+)="([^"]+)"/', $signed->getHeaderLine('signature'), $m, \PREG_PATTERN_ORDER);
        $sigParts = array_combine($m[1], $m[2]);
        self::assertSame(self::OWNER . '#main-key', $sigParts['keyId'] ?? '');
    }

    /** 1 */
    public function test_deliver_to_inbox_signature_verifies(): void
    {
        [$signed, $aliceKeys] = $this->signedRoundTrip();
        self::assertTrue((new MessageVerifier())->verify($signed, $aliceKeys['public']));
    }

    /** 1 */
    public function test_deliver_to_inbox_signature_rejects_wrong_key(): void
    {
        [$signed] = $this->signedRoundTrip();
        self::assertFalse((new MessageVerifier())->verifySignature($signed, Keys::generate()['public']));
    }

    /** @return array{0: \Psr\Http\Message\RequestInterface, 1: array} the delivered request and the signing keys */
    private function signedRoundTrip(): array
    {
        $aliceKeys = Keys::generate();
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $aliceKeys, 'alice', 1);
        $modx->actors[] = $actor;
        $delivery = new Delivery($modx, Http::client([new Response(202)], $log));
        $doc = [
            '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '/posts/7/activity',
            'type' => 'Create',
            'actor' => self::OWNER,
            'to' => [self::PUBLIC_AUDIENCE],
        ];
        $delivery->deliverToInbox('https://remote.example/inbox', $doc, $actor);
        return [$log->all()[0], $aliceKeys];
    }

    // --- 15. delivery: shared inboxes deduped, preferred over personal ---

    /** 15 */
    public function test_shared_inboxes_collapse_to_two_results(): void
    {
        [$results] = $this->sharedInboxDelivery();
        self::assertSame(['https://mastodon.test/inbox', 'https://misskey.test/inbox'], array_keys($results));
    }

    /** 15 */
    public function test_shared_inbox_result_shape(): void
    {
        [$results] = $this->sharedInboxDelivery();
        self::assertSame(
            ['ok' => true, 'status' => 202, 'error' => null],
            $results['https://mastodon.test/inbox'],
        );
    }

    /** 15 */
    public function test_shared_inboxes_exactly_two_posts(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        self::assertSame(2, count($log->posts()));
    }

    /** 15 */
    public function test_shared_inbox_post_uris(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        self::assertSame(
            ['https://mastodon.test/inbox', 'https://misskey.test/inbox'],
            array_map(fn($r) => (string)$r->getUri(), $log->posts()),
        );
    }

    /** 15 — 3 follower-doc GETs + 2 POSTs */
    public function test_shared_inboxes_five_requests_total(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        self::assertSame(5, count($log->all()));
    }

    /** 15 */
    public function test_delivered_payload_is_the_built_activity(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(
            [self::OWNER . '/posts/7/activity', 'Create', self::OWNER],
            [$payload['id'], $payload['type'], $payload['actor']],
        );
    }

    /** 15 */
    public function test_delivered_payload_object_built(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(self::OWNER . '/posts/7', $payload['object']['id']);
    }

    /** 15 */
    public function test_delivered_payload_audience(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame([self::OWNER . '/followers'], $payload['cc']);
    }

    /** @return array{0: array, 1: FakeModx, 2: Actor, 3: Delivery, 4: RequestLog} the three-follower shared-inbox delivery */
    private function sharedInboxDelivery(): array
    {
        $si1 = 'https://mastodon.test/inbox';
        $si2 = 'https://misskey.test/inbox';
        $docs = array_map(
            fn($d) => Http::jsonResponse($d),
            [
                Seeds::remoteActorDoc('https://mastodon.test/users/1', 'https://mastodon.test/users/1/inbox', self::FAKE_PEM, $si1),
                Seeds::remoteActorDoc('https://mastodon.test/users/2', 'https://mastodon.test/users/2/inbox', self::FAKE_PEM, $si1),
                Seeds::remoteActorDoc('https://misskey.test/users/3', 'https://misskey.test/users/3/inbox', self::FAKE_PEM, $si2),
            ],
        );
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv(
            array_merge($docs, [new Response(202), new Response(202)]),
            Keys::generate(),
        );
        self::addFollowerRow($modx, 1, 'https://mastodon.test/users/1');
        self::addFollowerRow($modx, 1, 'https://mastodon.test/users/2');
        self::addFollowerRow($modx, 1, 'https://misskey.test/users/3');
        $results = $delivery->deliver(self::activityRow($modx), $actor);
        return [$results, $modx, $actor, $delivery, $log];
    }

    // --- 16. delivery: directly addressed audience -----------------------

    /** 16 — stored addressing is historical; the live audience decides */
    public function test_a_historical_direct_target_is_not_replayed(): void
    {
        [$modx, $actor, $delivery] = $this->deliveryEnv([], Keys::generate());
        $activity = self::activityRow($modx, [
            'actor' => 1,
            'to' => json_encode([self::PUBLIC_AUDIENCE, 'https://direct.example/carol']),
        ]);
        self::assertSame([], $delivery->deliver($activity, $actor));
    }

    // --- 17. delivery: recipients override -------------------------------

    /** 17 */
    public function test_recipients_override_result(): void
    {
        [$modx, $actor, $delivery] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $results = $delivery->deliver(self::activityRow($modx), $actor, null, ['https://direct.example/dave']);
        self::assertSame(
            ['https://direct.example/dave/inbox' => ['ok' => true, 'status' => 204, 'error' => null]],
            $results,
        );
    }

    public function test_pending_activity_is_not_delivered_with_overrides(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $activity = self::activityRow($modx, ['approved' => 0]);

        $delivery->deliver($activity, $actor, ['type' => 'Create'], ['https://direct.example/dave']);

        self::assertSame([], $log->all());
    }

    public function test_missing_approval_column_blocks_delivery(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $modx->connect();
        $modx->pdo->existingColumns = [];
        $activity = self::activityRow($modx, ['approved' => 1]);

        $delivery->deliver($activity, $actor, ['type' => 'Create'], ['https://direct.example/dave']);

        self::assertSame([], $log->all());
    }

    public function test_approval_mode_blocks_an_approved_row_without_a_snapshot(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $modx->connect();
        $modx->pdo->existingColumns = ['approved'];
        $activity = self::activityRow($modx, ['approved' => 1]);

        $delivery->deliver($activity, $actor, ['type' => 'Create'], ['https://direct.example/dave']);

        self::assertSame([], $log->all());
    }

    public function test_unmoderated_activity_is_delivered(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $modx->config['activitypub.require_approval'] = false;
        $activity = self::activityRow($modx, ['approved' => 0]);

        $delivery->deliver($activity, $actor, ['type' => 'Create'], ['https://direct.example/dave']);

        self::assertCount(1, $log->posts());
    }

    public function test_approval_mode_does_not_hold_actor_level_inbox_delivery(): void
    {
        // outbound approval holds posts; an actor Update, a Reject or a
        // Like is not a post and is never held
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([new Response(204)], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $update = ['type' => 'Update', 'object' => ['type' => 'Person']];

        $result = $delivery->deliverToInbox('https://direct.example/dave/inbox', $update, $actor);

        self::assertTrue($result['ok']);
        self::assertSame($update, json_decode((string)$log->posts()[0]->getBody(), true));
    }

    public function test_approval_mode_delivers_the_snapshot_never_the_caller_document(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://direct.example/dave', 'https://direct.example/dave/inbox', self::FAKE_PEM)),
            new Response(204),
        ], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $snapshot = [
            'activity' => ['type' => 'Create', 'object' => ['id' => 'x', 'type' => 'Note', 'content' => 'the reviewed text']],
            'audience' => 'public',
            'crosspost' => null,
        ];
        $activity = self::activityRow($modx, ['approved' => 1, 'snapshot' => json_encode($snapshot)]);
        $modx->activities[] = $activity;
        Seeds::addResourceRow($modx, 42, ['pagetitle' => 'Live edit nobody reviewed']);

        $delivery->deliver($activity, $actor, ['type' => 'Create', 'object' => ['content' => 'live edit']], ['https://direct.example/dave']);

        $sent = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame('the reviewed text', $sent['object']['content']);
    }

    public function test_follow_accept_is_delivered_when_outbound_approval_is_requested(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([new Response(202)], Keys::generate());
        $modx->config['activitypub.require_approval'] = true;
        $accept = ['type' => 'Accept', 'object' => ['type' => 'Follow']];

        $result = $delivery->deliverToInbox('https://direct.example/dave/inbox', $accept, $actor);

        self::assertTrue($result['ok']);
        self::assertSame($accept, json_decode((string)$log->posts()[0]->getBody(), true));
    }

    public function test_follow_is_accepted_when_outbound_approval_is_requested(): void
    {
        $owner = 'https://social.mysite.tld/activitypub/users/alice';
        $remote = 'https://remote.example/bob';
        $remoteKeys = Keys::generate();
        $localKeys = Keys::generate();
        $doc = Seeds::remoteActorDoc($remote, $remote . '/inbox', $remoteKeys['public']);
        $log = new RequestLog();
        $modx = Seeds::modx();
        $modx->config['activitypub.require_approval'] = true;
        $modx->actors[] = Seeds::actor($modx, $localKeys, 'alice', 1, 0);
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)], $log),
            new HttpFactory(),
        );
        $request = Signature::inboxRequest(
            $owner . '/inbox', Seeds::followActivity($remote, $owner), $remote . '#main-key', $remoteKeys['private'], 'alice'
        );

        $response = $inbox->post($request);

        self::assertTrue(json_decode((string)$response->getBody(), true)['success']);
        self::assertCount(1, $modx->followers);
        self::assertSame(Seeds::expectedAccept($remote, $owner), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    // --- 18. delivery: 500 and timeout both logged as failures -----------

    /** @return array{0: array, 1: FakeModx, 2: RequestLog} the failing two-recipient delivery */
    private function failingDelivery(): array
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://a.test/u1', 'https://a.test/u1/inbox', self::FAKE_PEM)),
            Http::jsonResponse(Seeds::remoteActorDoc('https://b.test/u2', 'https://b.test/u2/inbox', self::FAKE_PEM)),
            new Response(500),
            new ConnectException('cURL error 28: Connection timed out after 10000 milliseconds', new Request('POST', 'https://b.test/u2/inbox')),
        ], Keys::generate());
        self::addFollowerRow($modx, 1, 'https://a.test/u1');
        self::addFollowerRow($modx, 1, 'https://b.test/u2');
        $results = $delivery->deliver(self::activityRow($modx), $actor);
        return [$results, $modx, $log];
    }

    /** 18 */
    public function test_http_500_is_a_failure(): void
    {
        [$results] = $this->failingDelivery();
        self::assertSame(
            ['ok' => false, 'status' => 500, 'error' => 'HTTP status 500'],
            $results['https://a.test/u1/inbox'],
        );
    }

    /** 18 */
    public function test_transport_timeout_is_a_failure(): void
    {
        [$results] = $this->failingDelivery();
        self::assertSame(
            ['ok' => false, 'status' => null, 'error' => 'cURL error 28: Connection timed out after 10000 milliseconds'],
            $results['https://b.test/u2/inbox'],
        );
    }

    /** 18 */
    public function test_failures_do_not_retry(): void
    {
        [, , $log] = $this->failingDelivery();
        self::assertSame(2, count($log->posts()));
    }

    /** 18 */
    public function test_http_500_warns(): void
    {
        [$results, $modx] = $this->failingDelivery();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'https://a.test/u1/inbox'));
    }

    // --- 19. delivery: no followers, no HTTP ------------------------------

    /** 19 */
    public function test_no_followers_empty_result(): void
    {
        [$modx, $actor, $delivery] = $this->deliveryEnv([], Keys::generate());
        self::assertSame([], $delivery->deliver(self::activityRow($modx), $actor));
    }

    /** 19 */
    public function test_no_followers_no_http(): void
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([], Keys::generate());
        $delivery->deliver(self::activityRow($modx), $actor);
        self::assertSame([], $log->all());
    }

    // --- 20. delivery: budget exceeded skips remaining POSTs -------------

    /** @return array{0: array, 1: FakeModx, 2: RequestLog} the exhausted-budget delivery */
    private function overBudgetDelivery(): array
    {
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://a.test/u1', 'https://a.test/u1/inbox', self::FAKE_PEM)),
            Http::jsonResponse(Seeds::remoteActorDoc('https://b.test/u2', 'https://b.test/u2/inbox', self::FAKE_PEM)),
        ], Keys::generate(), ['budget' => -1.0]);
        self::addFollowerRow($modx, 1, 'https://a.test/u1');
        self::addFollowerRow($modx, 1, 'https://b.test/u2');
        $results = $delivery->deliver(self::activityRow($modx), $actor);
        return [$results, $modx, $log];
    }

    /** 20 — resolution is budgeted too, so only the recipient URIs are known */
    public function test_over_budget_skips_both_recipients(): void
    {
        [$results] = $this->overBudgetDelivery();
        self::assertSame([
            'https://a.test/u1' => ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'],
            'https://b.test/u2' => ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'],
        ], $results);
    }

    /** 20 */
    public function test_over_budget_no_posts(): void
    {
        [, , $log] = $this->overBudgetDelivery();
        self::assertSame(0, count($log->posts()));
    }

    /** 20 */
    public function test_over_budget_no_fetches(): void
    {
        [, , $log] = $this->overBudgetDelivery();
        self::assertSame(0, count($log->gets()));
    }

    /** 20 */
    public function test_over_budget_warns_once(): void
    {
        [$results, $modx] = $this->overBudgetDelivery();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'delivery budget exceeded'));
    }

    /** 20 — a slow resolve phase must not start a fresh POST budget */
    public function test_slow_resolution_does_not_reopen_the_post_budget(): void
    {
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $slowDoc = static function (): Response {
            usleep(80000);
            return Http::jsonResponse(Seeds::remoteActorDoc(
                'https://a.test/u1',
                'https://a.test/u1/inbox',
                self::FAKE_PEM,
            ));
        };
        $delivery = new Delivery($modx, Http::client([$slowDoc], $log), ['budget' => 0.05]);
        self::addFollowerRow($modx, 1, 'https://a.test/u1');
        self::addFollowerRow($modx, 1, 'https://b.test/u2');

        $results = $delivery->deliver(self::activityRow($modx), $actor);

        self::assertCount(1, $log->gets());
        self::assertSame(0, count($log->posts()));
        self::assertSame('delivery budget exceeded', $results['https://a.test/u1/inbox']['error']);
        self::assertSame('delivery budget exceeded', $results['https://b.test/u2']['error']);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'delivery budget exceeded'));
    }

    /** 20 — the resolved transport options, clamped to the two budget phases */
    public function test_delivery_requests_clamp_timeouts_and_disable_redirects(): void
    {
        [, , , , $log] = $this->sharedInboxDelivery();
        self::assertCount(5, $log->options);
        foreach ($log->all() as $index => $request) {
            $options = $log->optionsAt($index);
            $ceiling = $request->getMethod() === 'GET' ? 3.0 : 5.0;
            self::assertFalse($options['allow_redirects'], $request->getMethod() . ' redirects');
            self::assertFalse($options['http_errors'], $request->getMethod() . ' http_errors');
            self::assertGreaterThanOrEqual(0.1, $options['timeout']);
            self::assertLessThanOrEqual($ceiling, $options['timeout']);
            self::assertLessThanOrEqual(3.0, $options['connect_timeout']);
        }
    }

    /** 20 — the single-inbox path has no deadline: the 10 s / 3 s ceilings apply */
    public function test_deliver_to_inbox_transport_options(): void
    {
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $delivery = new Delivery($modx, Http::client([new Response(202)], $log));
        $delivery->deliverToInbox('https://remote.example/inbox', [
            '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
            'type' => 'Create',
        ], $actor);

        $options = $log->optionsAt(0);
        self::assertEquals(10.0, $options['timeout']);
        self::assertEquals(3.0, $options['connect_timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    /** 20 — http_errors off under Guzzle's real middleware: 500 is a status */
    public function test_http_500_reported_under_real_middleware(): void
    {
        [$results] = $this->middlewareFailureDelivery(new Response(500));
        self::assertSame(
            ['ok' => false, 'status' => 500, 'error' => 'HTTP status 500'],
            $results['https://a.test/u1/inbox'],
        );
    }

    /** 20 */
    public function test_http_404_reported_under_real_middleware(): void
    {
        [$results] = $this->middlewareFailureDelivery(new Response(404));
        self::assertSame(
            ['ok' => false, 'status' => 404, 'error' => 'HTTP status 404'],
            $results['https://a.test/u1/inbox'],
        );
    }

    /** @return array{0: array} one follower whose POST fails with $failure */
    private function middlewareFailureDelivery(Response $failure): array
    {
        [$modx, $actor, $delivery] = $this->deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc('https://a.test/u1', 'https://a.test/u1/inbox', self::FAKE_PEM)),
            $failure,
        ], Keys::generate(), [], true);
        self::addFollowerRow($modx, 1, 'https://a.test/u1');
        return [$delivery->deliver(self::activityRow($modx), $actor)];
    }

    /** 20 — result completeness: an unfetchable follower is visible */
    public function test_unreachable_follower_is_reported(): void
    {
        $uri = 'https://dead.test/u1';
        [$modx, $actor, $delivery, $log] = $this->deliveryEnv([
            new ConnectException('cURL error 28: timed out', new Request('GET', $uri)),
        ], Keys::generate());
        self::addFollowerRow($modx, 1, $uri);

        $results = $delivery->deliver(self::activityRow($modx), $actor);

        self::assertSame(
            [$uri => ['ok' => false, 'status' => null, 'error' => 'actor unreachable']],
            $results,
        );
        self::assertSame(0, count($log->posts()));
    }

    /** 20 — a dead actor is remembered instead of re-fetched every publish */
    public function test_failed_fetch_is_negative_cached(): void
    {
        $uri = 'https://dead.test/u1';
        $modx = Seeds::modx();
        $modx->cacheManager = new FakeCacheManager();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $log = new RequestLog();
        $delivery = new Delivery($modx, Http::client([
            new ConnectException('cURL error 28: timed out', new Request('GET', $uri)),
        ], $log));
        self::addFollowerRow($modx, 1, $uri);

        $first = $delivery->deliver(self::activityRow($modx), $actor);
        $second = $delivery->deliver(self::activityRow($modx), $actor);

        self::assertCount(1, $log->gets());
        self::assertSame('actor unreachable', $first[$uri]['error']);
        self::assertSame('actor unreachable', $second[$uri]['error']);
    }

    /** 20 — once the tombstone expires, a success is cached and delivered */
    public function test_success_after_negative_cache_expiry_delivers(): void
    {
        $uri = 'https://flaky.test/u1';
        $inbox = $uri . '/inbox';
        $modx = Seeds::modx();
        $modx->cacheManager = new FakeCacheManager();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $log = new RequestLog();
        $delivery = new Delivery($modx, Http::client([
            new ConnectException('cURL error 28: timed out', new Request('GET', $uri)),
            Http::jsonResponse(Seeds::remoteActorDoc($uri, $inbox, self::FAKE_PEM)),
            new Response(202),
        ], $log));
        self::addFollowerRow($modx, 1, $uri);

        $delivery->deliver(self::activityRow($modx), $actor);
        unset($modx->cacheManager->store['actors/miss/' . md5($uri)]); // the TTL elapsed
        $results = $delivery->deliver(self::activityRow($modx), $actor);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $results[$inbox]);
        self::assertArrayHasKey('actors/' . md5($uri), $modx->cacheManager->store);
        self::assertCount(2, $log->gets());
    }

    // --- 21. delivery: key generation impossible --------------------------

    /** 21 */
    public function test_broken_key_global_failure_entry(): void
    {
        [$results] = $this->brokenKeyDelivery(new BrokenKeyActor(['id' => 1, 'username' => 'alice']));
        self::assertSame(
            [self::OWNER => ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable']],
            $results,
        );
    }

    /** 21 */
    public function test_broken_key_no_http(): void
    {
        [, $log] = $this->brokenKeyDelivery(new BrokenKeyActor(['id' => 1, 'username' => 'alice']));
        self::assertSame([], $log->all());
    }

    /** 21 */
    public function test_broken_key_error_logged(): void
    {
        [$results, $log, $modx] = $this->brokenKeyDelivery(new BrokenKeyActor(['id' => 1, 'username' => 'alice']));
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_ERROR, 'keypair'));
    }

    /** 21 — private key column empty although the keypair "exists" */
    public function test_empty_privatekey_failure(): void
    {
        [$results] = $this->brokenKeyDelivery(new EmptyKeyActor(['id' => 1, 'username' => 'alice']));
        self::assertSame(
            [self::OWNER => ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable']],
            $results,
        );
    }

    /** 21 */
    public function test_empty_privatekey_error_logged(): void
    {
        [$results, $log, $modx] = $this->brokenKeyDelivery(new EmptyKeyActor(['id' => 1, 'username' => 'alice']));
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_ERROR, 'no private key'));
    }

    /** @return array{0: array, 1: RequestLog, 2: FakeModx} a delivery whose actor cannot produce a private key */
    private function brokenKeyDelivery(FakeActor $actor): array
    {
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor->modx = $modx;
        $delivery = new Delivery($modx, Http::client([], $log));
        $results = $delivery->deliver(self::activityRow($modx), $actor);
        return [$results, $log, $modx];
    }

    // --- 22. service: deliverActivity delegates and caches the Delivery ---

    /** 22 */
    public function test_deliver_activity_without_followers_is_empty(): void
    {
        [$modx, $svc, $actor] = $this->delegationEnv();
        self::assertSame([], $svc->deliverActivity(self::activityRow($modx), $actor));
    }

    /** 22 */
    public function test_delivery_lazily_created(): void
    {
        [$modx, $svc, $actor] = $this->delegationEnv();
        $svc->deliverActivity(self::activityRow($modx), $actor);
        $ref = new \ReflectionProperty(Service::class, 'delivery');
        self::assertInstanceOf(Delivery::class, $ref->getValue($svc));
    }

    /** 22 */
    public function test_deliver_activity_second_call_still_works(): void
    {
        [$modx, $svc, $actor] = $this->delegationEnv();
        $svc->deliverActivity(self::activityRow($modx), $actor);
        self::assertSame([], $svc->deliverActivity(self::activityRow($modx), $actor));
    }

    /** 22 — injected delivery: results pass through unchanged */
    public function test_injected_delivery_result(): void
    {
        $keys = Keys::generate();
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $keys, 'alice', 1);
        $modx->actors[] = $actor;
        $svc = self::service($modx);
        $injected = new Delivery($modx, Http::client([
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/u1', 'https://mastodon.test/u1/inbox', $keys['public'])),
            new Response(202),
        ], $log));
        (new \ReflectionProperty(Service::class, 'delivery'))->setValue($svc, $injected);
        self::addFollowerRow($modx, 1, 'https://mastodon.test/u1');
        self::assertSame(
            ['https://mastodon.test/u1/inbox' => ['ok' => true, 'status' => 202, 'error' => null]],
            $svc->deliverActivity(self::activityRow($modx), $actor),
        );
    }

    /** @return array{0: FakeModx, 1: Service, 2: Actor} the delegation environment (no followers) */
    private function delegationEnv(): array
    {
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        return [$modx, self::service($modx), $actor];
    }

    // --- 23. plugin: delivery attached at the seam -------------------------

    /** 23 */
    public function test_plugin_create_delivers_once(): void
    {
        [, $recording] = $this->createdPublishEnv();
        self::assertSame(1, count($recording->delivered));
    }

    /** 23 */
    public function test_plugin_delivers_the_saved_row(): void
    {
        [$modx, $recording] = $this->createdPublishEnv();
        self::assertSame($modx->activities[0], $recording->delivered[0][0]);
    }

    /** 23 */
    public function test_plugin_delivers_with_the_site_actor(): void
    {
        [$modx, $recording] = $this->createdPublishEnv();
        self::assertSame($modx->actors[0], $recording->delivered[0][1]);
    }

    /** 23 */
    public function test_plugin_update_delivers(): void
    {
        [, $recording] = $this->publishSequenceEnv();
        self::assertSame('Update', $recording->delivered[1][0]->get('action'));
    }

    /** 23 */
    public function test_plugin_delete_delivers(): void
    {
        [, $recording] = $this->publishSequenceEnv();
        self::assertSame('Delete', $recording->delivered[2][0]->get('action'));
    }

    /** 23 */
    public function test_plugin_delete_delivers_tombstone_type(): void
    {
        [, $recording] = $this->publishSequenceEnv();
        self::assertSame('Tombstone', $recording->delivered[2][0]->get('type'));
    }

    /** 23 */
    public function test_plugin_three_rows_saved(): void
    {
        [$modx] = $this->publishSequenceEnv();
        self::assertSame(3, count($modx->activities));
    }

    /** 23 — never-published doc: no row, no delivery */
    public function test_plugin_no_delivery_without_a_row(): void
    {
        $modx = self::freshModx(RecordingService::class);
        $recording = $modx->services->items['activitypub'];
        PluginEvent::run($modx, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['published' => 0])]);
        self::assertSame(0, count($recording->delivered));
    }

    /** 23 — a throwing Delivery must not abort the save */
    public function test_plugin_row_saved_despite_delivery_crash(): void
    {
        [$modx] = $this->throwingDeliveryEnv();
        self::assertSame(1, count($modx->activities));
    }

    /** 23 */
    public function test_plugin_delivery_crash_error_logged(): void
    {
        [$modx] = $this->throwingDeliveryEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_ERROR, 'unable to deliver'));
    }

    /** @return array{0: FakeModx} the publish env wired to a delivery that throws */
    private function throwingDeliveryEnv(): array
    {
        $modx = self::freshModx(ThrowingDeliveryService::class);
        PluginEvent::run($modx, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource()]);
        return [$modx];
    }

    /** 23 — real end-to-end: plugin -> service -> Delivery -> signed POST */
    public function test_e2e_row_saved(): void
    {
        [$modx] = $this->endToEndEnv();
        self::assertSame(1, count($modx->activities));
    }

    /** 23 */
    public function test_e2e_one_post(): void
    {
        [, $log] = $this->endToEndEnv();
        self::assertSame(1, count($log->posts()));
    }

    /** 23 */
    public function test_e2e_post_to_follower_inbox(): void
    {
        [, $log] = $this->endToEndEnv();
        self::assertSame('https://mastodon.test/u9/inbox', (string)$log->posts()[0]->getUri());
    }

    /** 23 */
    public function test_e2e_payload_activity(): void
    {
        [, $log] = $this->endToEndEnv();
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(
            ['Create', 'https://social.mysite.tld/activitypub/users/test-site'],
            [$payload['type'], $payload['actor']],
        );
    }

    /** 23 */
    public function test_e2e_payload_signed(): void
    {
        [$modx, $log] = $this->endToEndEnv();
        self::assertTrue(
            (new MessageVerifier())->verify($log->posts()[0], $modx->actors[0]->get('publickey')),
        );
    }

    /** @return array{0: FakeModx, 1: RequestLog} the end-to-end publish over a recorded delivery */
    private function endToEndEnv(): array
    {
        $bobKeys = Keys::generate();
        $log = new RequestLog();
        $modx = self::freshModx();
        $endToEnd = $modx->services->items['activitypub'];
        $siteActor = $endToEnd->ensureSiteActor();
        self::addFollowerRow($modx, (int)$siteActor->get('id'), 'https://mastodon.test/u9');
        $e2eDelivery = new Delivery($modx, Http::client([
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/u9', 'https://mastodon.test/u9/inbox', $bobKeys['public'])),
            new Response(202),
        ], $log));
        (new \ReflectionProperty(Service::class, 'delivery'))->setValue($endToEnd, $e2eDelivery);
        PluginEvent::run($modx, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource()]);
        return [$modx, $log];
    }
}

/** The delivery recorder the seam tests wire in place of the real pipeline. */
final class RecordingService extends Service
{
    public array $delivered = [];

    public function deliverActivity(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        $this->delivered[] = [$activity, $actor];
        return [];
    }
}

/** A delivery that crashes, to prove the save survives it. */
final class ThrowingDeliveryService extends Service
{
    public function deliverActivity(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        throw new \RuntimeException('remote inboxes unreachable');
    }
}

/** Key generation is impossible: getPublicKey throws. */
final class BrokenKeyActor extends FakeActor
{
    public function getPublicKey(): string
    {
        throw new \RuntimeException('openssl unavailable');
    }
}

/** The keypair "generated" but the private key never persists. */
final class EmptyKeyActor extends FakeActor
{
    public function getPublicKey(): string
    {
        $this->set('publickey', $this->get('publickey') ?: 'PUB-PEM');
        return 'PUB-PEM';
    }
}
