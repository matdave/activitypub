<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\TargetResolver;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The inbound storage: the signature matrix (401/403), the status-code
 * matrix per activity type, the Inbound rows with their resolved local
 * targets, redelivery dedupe, the undo of a Like/Announce, Delete of actors
 * and retracted posts, the inbox GET collections with paging, the key and
 * actor caches and the TargetResolver.
 *
 * Port of tests/ap_phase4a_test.php — one test method per old check(), the
 * old label (1.1, 2.1, ...) named in a comment on the matching assertion.
 * Byte-exact JSON stays byte-exact: assertSame over the decoded body,
 * never a canonicalizing json assertion.
 */
final class InboxStorageTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = 'https://social.mysite.tld/activitypub/users/alice/posts/7';
    private const POST8 = 'https://social.mysite.tld/activitypub/users/dave/posts/8';
    private const BOB = 'https://remote.example/bob';
    private const CAROL = 'https://remote.example/carol';
    private const ERIN = 'https://remote.example/@erin';
    private const GINA = 'https://mastodon.example/users/gina';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const CREATE_URI = 'https://remote.example/bob/statuses/101/activity';
    private const REPLY_URI = 'https://remote.example/bob/statuses/101';

    /** The canonical Like bob delivers on alice's post 7. */
    private const LIKE = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example/bob#likes/1',
        'type' => 'Like',
        'actor' => self::BOB,
        'object' => self::POST7,
    ];

    /** The reply Create bob delivers on alice's post 7. */
    private const REPLY_ACTIVITY = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => self::CREATE_URI,
        'type' => 'Create',
        'actor' => self::BOB,
        'object' => ['id' => self::REPLY_URI, 'type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'nice post'],
    ];

    /**
     * Fresh environment: alice (1) + dave (2) with activities 7/8 on
     * resources 42/43 and the cache manager installed. $responses are
     * queued on the recorded client.
     *
     * @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog, 3: FakeCacheManager}
     */
    private static function env(array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $cache = new FakeCacheManager();
        $modx->cacheManager = $cache;
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        self::addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1]);
        self::addActivityRow($modx, ['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 2, 'public' => 1]);
        self::addResourceRow($modx, 42);
        self::addResourceRow($modx, 43);
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client($responses, $log),
            new HttpFactory(),
        );
        return [$modx, $inbox, $log, $cache];
    }

    /** The remote actor document a remote server serves for its key fetch. */
    private static function remoteActorDoc(array $keys, string $uri, string $inbox): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $uri,
            'type' => 'Person',
            'inbox' => $inbox,
            'publicKey' => ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => $keys['public']],
        ];
    }

    private static function bobDoc(array $bobKeys): array
    {
        return self::remoteActorDoc($bobKeys, self::BOB, self::BOB . '/inbox');
    }

    /** A signed inbox POST as a remote server delivers it (alias alice). */
    private static function likePost(string $url, array $activity, array $keys, ?string $alias = 'alice'): ServerRequest
    {
        return Signature::inboxRequest($url, $activity, self::keyIdOf($activity), $keys['private'], $alias);
    }

    /** The keyId of an activity: its actor URI + #main-key. */
    private static function keyIdOf(array $activity): string
    {
        return (is_string($activity['actor'] ?? null) ? $activity['actor'] : '') . '#main-key';
    }

    /** A stored approved follower row. */
    private static function addFollowerRow(QueryApplyingModx $modx, int $actorId, string $user): FakeFollower
    {
        $row = new FakeFollower(['id' => 900 + count($modx->followers), 'actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
        return $row;
    }

    /** A stored inbound row. */
    private static function addInboundRow(QueryApplyingModx $modx, array $data): FakeInbound
    {
        $row = new FakeInbound($data + ['createdon' => 1000]);
        $row->modx = $modx;
        if (!isset($row->data['id'])) {
            $row->data['id'] = 500 + count($modx->inbounds);
        }
        $modx->inbounds[] = $row;
        return $row;
    }

    /** A stored activity row. */
    private static function addActivityRow(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    /** A stored resource row. */
    private static function addResourceRow(QueryApplyingModx $modx, int $id): FakeResource
    {
        $row = new FakeResource(['id' => $id, 'pagetitle' => 'P' . $id, 'published' => 1, 'deleted' => 0]);
        $modx->resources[$id] = $row;
        return $row;
    }

    /** The GET request on the inbox collections (page through the query params). */
    private static function getInboxRequest(string $url, ?string $alias = 'alice', int $page = 0): ServerRequest
    {
        $request = new ServerRequest('GET', $url . ($page > 0 ? '?page=' . $page : ''));
        if ($alias !== null) {
            $request = $request->withAttribute('alias', $alias);
        }
        return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
    }

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }

    public function test_reply_requires_approval_before_it_is_visible_and_can_still_be_deleted(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $modx->config['activitypub.inbound_require_approval'] = '1';

        self::assertSame(202, $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $keys))->getStatusCode());
        self::assertCount(1, $modx->inbounds);
        self::assertSame(0, (int)$modx->inbounds[0]->get('approved'));
        self::assertSame(0, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['totalItems']);

        $delete = ['id' => self::BOB . '/delete/1', 'type' => 'Delete', 'actor' => self::BOB, 'object' => self::REPLY_URI];
        self::assertSame(202, $inbox->post(self::likePost(self::INBOX_URL, $delete, $keys))->getStatusCode());
        self::assertCount(0, $modx->inbounds);
        self::assertSame(202, $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $keys))->getStatusCode());
        array_values($modx->inbounds)[0]->set('approved', 1);
        self::assertSame(1, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['totalItems']);
    }

    public function test_new_muted_interactions_are_stored_hidden_and_can_be_retracted(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $mute = new FakeMute(['actor' => 1, 'remote' => self::BOB]);
        $mute->modx = $modx;
        $mute->save();
        self::assertSame(202, $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $keys))->getStatusCode());
        self::assertCount(1, $modx->inbounds);
        self::assertSame(0, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['totalItems']);
        $mute->remove();
        self::assertSame(1, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['totalItems']);
        $undo = ['id' => self::BOB . '/undo/1', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::LIKE];
        self::assertSame(202, $inbox->post(self::likePost(self::INBOX_URL, $undo, $keys))->getStatusCode());
        self::assertCount(0, $modx->inbounds);
    }

    public function test_missing_approval_column_fails_closed(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $modx->connect();
        $modx->pdo->existingColumns = [];
        try {
            $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $keys));
            self::fail('Missing schema must reject inbound writes');
        } catch (RestfulException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
        self::assertCount(0, $modx->inbounds);
        try {
            $inbox->get(self::getInboxRequest(self::INBOX_URL));
            self::fail('Missing schema must reject inbox reads');
        } catch (RestfulException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
    }

    // --- 1. signature enforcement matrix ----------------------------------

    /** 1.1 */
    public function test_unsigned_post_status_401(): void
    {
        [$modx, $inbox] = self::env();
        $unsigned = new ServerRequest('POST', self::INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode(self::LIKE));
        $unsigned = $unsigned->withParsedBody(self::LIKE)->withAttribute('alias', 'alice');
        self::assertSame(401, $inbox->post($unsigned)->getStatusCode());
    }

    /** 1.1 */
    public function test_unsigned_post_body_success_false(): void
    {
        [$modx, $inbox] = self::env();
        $unsigned = new ServerRequest('POST', self::INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode(self::LIKE));
        $unsigned = $unsigned->withParsedBody(self::LIKE)->withAttribute('alias', 'alice');
        self::assertFalse(self::bodyOf($inbox->post($unsigned))['success']);
    }

    /** 1.1 */
    public function test_unsigned_post_no_rows(): void
    {
        [$modx, $inbox] = self::env();
        $unsigned = new ServerRequest('POST', self::INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode(self::LIKE));
        $unsigned = $unsigned->withParsedBody(self::LIKE)->withAttribute('alias', 'alice');
        $inbox->post($unsigned);
        self::assertSame(0, count($modx->inbounds));
    }

    /** 1.1 */
    public function test_unsigned_post_no_http(): void
    {
        [$modx, $inbox, $log] = self::env();
        $unsigned = new ServerRequest('POST', self::INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode(self::LIKE));
        $unsigned = $unsigned->withParsedBody(self::LIKE)->withAttribute('alias', 'alice');
        $inbox->post($unsigned);
        self::assertSame([], $log->all());
    }

    /** 1.2 — signature fails verification (trudy signs with bob's keyId) */
    public function test_bad_signature_status_401(): void
    {
        [$resp] = $this->badSignatureEnv();
        self::assertSame(401, $resp->getStatusCode());
    }

    /** 1.2 */
    public function test_bad_signature_body_success_false(): void
    {
        [$resp] = $this->badSignatureEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 1.2 */
    public function test_bad_signature_no_rows(): void
    {
        [$resp, $modx] = $this->badSignatureEnv();
        self::assertSame(0, count($modx->inbounds));
    }

    /** 1.2 */
    public function test_bad_signature_exactly_one_get(): void
    {
        [$resp, $modx, $log] = $this->badSignatureEnv();
        self::assertSame(1, count($log->all()));
    }

    /** @return array{0: Response, 1: QueryApplyingModx, 2: RequestLog} the trudy-signed Like over bob's keyId */
    private function badSignatureEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $badSig = Signature::inboxRequest(self::INBOX_URL, self::LIKE, self::BOB . '#main-key', Keys::generate()['private']);
        $resp = $inbox->post($badSig);
        return [$resp, $modx, $log];
    }

    /** 1.3 — spoofed: valid trudy signature but the activity claims bob */
    public function test_spoofed_actor_status_403(): void
    {
        [$resp] = $this->spoofedActorEnv();
        self::assertSame(403, $resp->getStatusCode());
    }

    /** 1.3 */
    public function test_spoofed_actor_body_success_false(): void
    {
        [$resp] = $this->spoofedActorEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 1.3 */
    public function test_spoofed_actor_no_rows(): void
    {
        [$resp, $modx] = $this->spoofedActorEnv();
        self::assertSame(0, count($modx->inbounds));
    }

    /** 1.3 */
    public function test_spoofed_actor_warn_logged(): void
    {
        [$resp, $modx] = $this->spoofedActorEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'rejecting'));
    }

    /** @return array{0: Response, 1: QueryApplyingModx} the Like claiming bob but signed by trudy */
    private function spoofedActorEnv(): array
    {
        $trudyKeys = Keys::generate();
        $trudy = 'https://trudy.example/trudy';
        [$modx, $inbox] = self::env([Http::jsonResponse(self::remoteActorDoc($trudyKeys, $trudy, $trudy . '/inbox'))]);
        $spoofed = Signature::inboxRequest(self::INBOX_URL, self::LIKE, $trudy . '#main-key', $trudyKeys['private']);
        $resp = $inbox->post($spoofed);
        return [$resp, $modx];
    }

    /** 1.4 — valid signed Like */
    public function test_valid_like_status_202(): void
    {
        [$resp] = $this->storedLikeEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 1.4 */
    public function test_valid_like_body_success_true(): void
    {
        [$resp] = $this->storedLikeEnv();
        self::assertTrue(self::bodyOf($resp)['success']);
    }

    /** 1.4 */
    public function test_valid_like_one_row(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 1.4 */
    public function test_valid_like_row_actor(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(self::BOB, $modx->inbounds[0]->get('actor'));
    }

    /** 1.4 */
    public function test_valid_like_row_type(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame('Like', $modx->inbounds[0]->get('type'));
    }

    /** 1.4 */
    public function test_valid_like_row_remoteid(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(self::BOB . '#likes/1', $modx->inbounds[0]->get('remoteid'));
    }

    /** 1.4 */
    public function test_valid_like_row_target(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(self::POST7, $modx->inbounds[0]->get('target'));
    }

    /** 1.4 */
    public function test_valid_like_row_resource_resolved(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(42, $modx->inbounds[0]->get('resource'));
    }

    /** 1.4 — payload is raw JSON (byte-exact) */
    public function test_valid_like_payload_is_raw_json(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertSame(json_encode(self::LIKE), $modx->inbounds[0]->get('payload'));
    }

    /** 1.4 */
    public function test_valid_like_createdon_set(): void
    {
        [$resp, $modx] = $this->storedLikeEnv();
        self::assertTrue((int)$modx->inbounds[0]->get('createdon') > 0);
    }

    /** @return array{0: Response, 1: QueryApplyingModx} the valid bob Like already delivered */
    private function storedLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $resp = $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        return [$resp, $modx];
    }

    // --- 2. Create storage with local-target resolution --------------------

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog, 3: Response, 4: array} the bob reply Create delivered */
    private function storedReplyEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $resp = $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $bobKeys));
        return [$modx, $inbox, $log, $resp, $bobKeys];
    }

    /** 2.1 */
    public function test_reply_create_status_202(): void
    {
        [, , , $resp] = $this->storedReplyEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 2.1 */
    public function test_reply_create_one_row(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 2.1 */
    public function test_reply_create_row_actor(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(self::BOB, $modx->inbounds[0]->get('actor'));
    }

    /** 2.1 */
    public function test_reply_create_row_type(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame('Create', $modx->inbounds[0]->get('type'));
    }

    /** 2.1 */
    public function test_reply_create_row_remoteid(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(self::CREATE_URI, $modx->inbounds[0]->get('remoteid'));
    }

    /** 2.1 */
    public function test_reply_create_row_target_is_reply_object_id(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(self::REPLY_URI, $modx->inbounds[0]->get('target'));
    }

    /** 2.1 */
    public function test_reply_create_row_resource_resolved_via_in_reply_to(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(42, $modx->inbounds[0]->get('resource'));
    }

    /** 2.1 — payload raw (byte-exact) */
    public function test_reply_create_payload_raw(): void
    {
        [$modx] = $this->storedReplyEnv();
        self::assertSame(json_encode(self::REPLY_ACTIVITY), $modx->inbounds[0]->get('payload'));
    }

    /** 2.2 — redelivery of the same activity: skipped silently */
    public function test_reply_redelivery_202(): void
    {
        [$modx, $inbox, , , $bobKeys] = $this->storedReplyEnv();
        $resp2 = $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $bobKeys));
        self::assertSame(202, $resp2->getStatusCode());
    }

    /** 2.2 */
    public function test_reply_redelivery_still_one_row(): void
    {
        [$modx, $inbox, , , $bobKeys] = $this->storedReplyEnv();
        $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $bobKeys));
        self::assertSame(1, count($modx->inbounds));
    }

    /** 2.2 */
    public function test_reply_redelivery_row_not_re_saved(): void
    {
        [$modx, $inbox, , , $bobKeys] = $this->storedReplyEnv();
        $inbox->post(self::likePost(self::INBOX_URL, self::REPLY_ACTIVITY, $bobKeys));
        self::assertSame(1, $modx->inbounds[0]->saved);
    }

    /** 2.3 — Create whose object is a plain remote URI: no local resource */
    public function test_plain_create_row_stored(): void
    {
        [$modx] = $this->plainCreateEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 2.3 */
    public function test_plain_create_target_is_object_uri(): void
    {
        [$modx] = $this->plainCreateEnv();
        self::assertSame(self::BOB . '/statuses/102', $modx->inbounds[0]->get('target'));
    }

    /** 2.3 */
    public function test_plain_create_resource_null(): void
    {
        [$modx] = $this->plainCreateEnv();
        self::assertNull($modx->inbounds[0]->get('resource'));
    }

    /** @return array{0: QueryApplyingModx} the plain-uri Create delivered */
    private function plainCreateEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $plainCreate = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '/statuses/102/activity',
            'type' => 'Create',
            'actor' => self::BOB,
            'object' => self::BOB . '/statuses/102',
        ];
        $inbox->post(self::likePost(self::INBOX_URL, $plainCreate, $bobKeys));
        return [$modx];
    }

    /** 2.4 — Create with an id-less embedded object: target falls back to inReplyTo */
    public function test_idless_create_row_stored(): void
    {
        [$modx] = $this->idlessCreateEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 2.4 */
    public function test_idless_create_target_is_in_reply_to(): void
    {
        [$modx] = $this->idlessCreateEnv();
        self::assertSame(self::POST7, $modx->inbounds[0]->get('target'));
    }

    /** 2.4 */
    public function test_idless_create_resource_resolved(): void
    {
        [$modx] = $this->idlessCreateEnv();
        self::assertSame(42, $modx->inbounds[0]->get('resource'));
    }

    /** 2.4 */
    public function test_idless_create_remoteid_null(): void
    {
        [$modx] = $this->idlessCreateEnv();
        self::assertNull($modx->inbounds[0]->get('remoteid'));
    }

    /** 2.5 — no remoteid and no object id: redelivery deduped by actor+type+target */
    public function test_idless_create_redelivery_deduped(): void
    {
        [$modx, $inbox, , $bobKeys] = $this->idlessCreateEnv();
        $inbox->post(self::likePost(self::INBOX_URL, $this->idlessCreate(), $bobKeys));
        self::assertSame(1, count($modx->inbounds));
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog, 3: array} the id-less Create delivered */
    private function idlessCreateEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $inbox->post(self::likePost(self::INBOX_URL, $this->idlessCreate(), $bobKeys));
        return [$modx, $inbox, $log, $bobKeys];
    }

    private function idlessCreate(): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'actor' => self::BOB,
            'object' => ['type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'anon reply'],
        ];
    }

    // --- 3. Like/Announce idempotency --------------------------------------

    /** 3.1 — Like redelivered with a different remoteid, same actor+type+target */
    public function test_like_different_remoteid_deduped(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        $likeAgain = self::LIKE;
        $likeAgain['id'] = self::BOB . '#likes/2';
        $inbox->post(self::likePost(self::INBOX_URL, $likeAgain, $bobKeys));
        self::assertSame(1, count($modx->inbounds));
    }

    /** 3.2 — Like with no remoteid at all: deduped on actor+type+target */
    public function test_like_without_id_deduped(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $likeNoId = ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7];
        $inbox->post(self::likePost(self::INBOX_URL, $likeNoId, $bobKeys));
        $inbox->post(self::likePost(self::INBOX_URL, $likeNoId, $bobKeys));
        self::assertSame(1, count($modx->inbounds));
    }

    /** 3.2 */
    public function test_like_without_id_remoteid_null(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $likeNoId = ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7];
        $inbox->post(self::likePost(self::INBOX_URL, $likeNoId, $bobKeys));
        $inbox->post(self::likePost(self::INBOX_URL, $likeNoId, $bobKeys));
        self::assertNull($modx->inbounds[0]->get('remoteid'));
    }

    /** @return array{0: QueryApplyingModx, 1: Response} the Like + Announce pair delivered on the same post */
    private function likeAndAnnounceEnv(): array
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $inbox] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)),
            Http::jsonResponse(self::remoteActorDoc($carolKeys, self::CAROL, self::CAROL . '/inbox')),
        ]);
        $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        $announce = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::CAROL . '#boosts/9',
            'type' => 'Announce',
            'actor' => self::CAROL,
            'object' => self::POST7,
        ];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $announce, $carolKeys));
        return [$modx, $resp];
    }

    /** 3.3 */
    public function test_announce_202(): void
    {
        [, $resp] = $this->likeAndAnnounceEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 3.3 */
    public function test_announce_two_rows(): void
    {
        [$modx] = $this->likeAndAnnounceEnv();
        self::assertSame(2, count($modx->inbounds));
    }

    /** 3.3 */
    public function test_announce_row_type(): void
    {
        [$modx] = $this->likeAndAnnounceEnv();
        self::assertSame('Announce', $modx->inbounds[1]->get('type'));
    }

    /** 3.3 */
    public function test_announce_row_target(): void
    {
        [$modx] = $this->likeAndAnnounceEnv();
        self::assertSame(self::POST7, $modx->inbounds[1]->get('target'));
    }

    /** 3.3 */
    public function test_announce_row_actor(): void
    {
        [$modx] = $this->likeAndAnnounceEnv();
        self::assertSame(self::CAROL, $modx->inbounds[1]->get('actor'));
    }

    // --- 4. Undo Like/Announce ----------------------------------------------

    /** The embedded-Like undo bob sends. */
    private function undoLike(): array
    {
        return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/1', 'type' => 'Undo', 'actor' => self::BOB,
            'object' => ['id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7]];
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: Response, 3: FakeInbound, 4: array} the Like delivered then undone */
    private function undoneLikeEnv(array $undo): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        $row = $modx->inbounds[0];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $undo, $bobKeys));
        return [$modx, $inbox, $resp, $row, $bobKeys];
    }

    /** 4.1 — undo with embedded Like (has id) */
    public function test_undo_embedded_like_202(): void
    {
        [, , $resp] = $this->undoneLikeEnv($this->undoLike());
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 4.1 */
    public function test_undo_embedded_like_row_removed(): void
    {
        [$modx] = $this->undoneLikeEnv($this->undoLike());
        self::assertSame(0, count($modx->inbounds));
    }

    /** 4.1 */
    public function test_undo_embedded_like_remove_called(): void
    {
        [, , , $row] = $this->undoneLikeEnv($this->undoLike());
        self::assertTrue($row->removed > 0);
    }

    /** 4.2 — undo with the Like activity URI as a plain string object */
    public function test_undo_by_activity_uri_202(): void
    {
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/2', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::BOB . '#likes/1'];
        [, , $resp] = $this->undoneLikeEnv($undo);
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 4.2 */
    public function test_undo_by_activity_uri_row_removed(): void
    {
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/2', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::BOB . '#likes/1'];
        [$modx] = $this->undoneLikeEnv($undo);
        self::assertSame(0, count($modx->inbounds));
    }

    /** 4.3 — undo with the liked post URI as a plain string object */
    public function test_undo_by_target_uri_202(): void
    {
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/3', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::POST7];
        [, , $resp] = $this->undoneLikeEnv($undo);
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 4.3 */
    public function test_undo_by_target_uri_row_removed(): void
    {
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/3', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::POST7];
        [$modx] = $this->undoneLikeEnv($undo);
        self::assertSame(0, count($modx->inbounds));
    }

    /** 4.4 — undo of a Like with no matching row */
    public function test_unmatched_undo_status_200(): void
    {
        [$resp] = $this->unmatchedUndoEnv();
        self::assertSame(200, $resp->getStatusCode());
    }

    /** 4.4 */
    public function test_unmatched_undo_success_false(): void
    {
        [$resp] = $this->unmatchedUndoEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 4.4 */
    public function test_unmatched_undo_follower_row_kept(): void
    {
        [$resp, $modx] = $this->unmatchedUndoEnv();
        self::assertSame(1, count($modx->followers));
    }

    /** 4.4 */
    public function test_unmatched_undo_warn(): void
    {
        [$resp, $modx] = $this->unmatchedUndoEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'unhandled undo type Like'));
    }

    /** @return array{0: Response, 1: QueryApplyingModx} the undo of a Like nothing stored */
    private function unmatchedUndoEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        self::addFollowerRow($modx, 1, self::BOB);
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $this->undoLike(), $bobKeys));
        return [$resp, $modx];
    }

    /** 4.5 — undo of an embedded Announce without id: matched by target */
    public function test_undo_announce_202(): void
    {
        [$resp] = $this->undoneAnnounceEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 4.5 */
    public function test_undo_announce_row_removed(): void
    {
        [$resp, $modx] = $this->undoneAnnounceEnv();
        self::assertSame(0, count($modx->inbounds));
    }

    /** @return array{0: Response, 1: QueryApplyingModx} the carol Announce delivered then undone */
    private function undoneAnnounceEnv(): array
    {
        $carolKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::remoteActorDoc($carolKeys, self::CAROL, self::CAROL . '/inbox'))]);
        $announce = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::CAROL . '#boosts/9', 'type' => 'Announce', 'actor' => self::CAROL, 'object' => self::POST7];
        $inbox->post(self::likePost(self::INBOX_URL, $announce, $carolKeys));
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::CAROL . '#undo/1', 'type' => 'Undo', 'actor' => self::CAROL,
            'object' => ['type' => 'Announce', 'actor' => self::CAROL, 'object' => self::POST7]];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $undo, $carolKeys));
        return [$resp, $modx];
    }

    /** 4.6 — undo of a Follow still removes the follower (regression) */
    public function test_undo_follow_202(): void
    {
        [$resp] = $this->undoneFollowEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 4.6 */
    public function test_undo_follow_follower_removed(): void
    {
        [$resp, $modx] = $this->undoneFollowEnv();
        self::assertSame(0, count($modx->followers));
    }

    /** @return array{0: Response, 1: QueryApplyingModx} the undo of a Follow delivered */
    private function undoneFollowEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        self::addFollowerRow($modx, 1, self::BOB);
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/9', 'type' => 'Undo', 'actor' => self::BOB,
            'object' => ['type' => 'Follow', 'actor' => self::BOB, 'object' => self::OWNER]];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $undo, $bobKeys));
        return [$resp, $modx];
    }

    // --- 5. Delete -----------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Response} the bob actor-delete delivered (bob follows alice+dave, carol follows alice; bob and carol each liked post 7) */
    private function deletedActorEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        self::addFollowerRow($modx, 1, self::BOB);
        self::addFollowerRow($modx, 2, self::BOB);
        self::addFollowerRow($modx, 1, self::CAROL);
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'target' => self::POST7, 'payload' => '{}', 'id' => 501]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Like', 'target' => self::POST7, 'payload' => '{}', 'id' => 502]);
        $deleteBob = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#delete', 'type' => 'Delete', 'actor' => self::BOB, 'object' => self::BOB];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $deleteBob, $bobKeys));
        return [$modx, $resp];
    }

    /** 5.1 */
    public function test_actor_delete_202(): void
    {
        [, $resp] = $this->deletedActorEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 5.1 */
    public function test_actor_delete_bob_follower_rows_gone(): void
    {
        [$modx] = $this->deletedActorEnv();
        self::assertSame(0, count(array_filter($modx->followers, fn($f) => $f->get('user') === self::BOB)));
    }

    /** 5.1 */
    public function test_actor_delete_carol_follower_row_kept(): void
    {
        [$modx] = $this->deletedActorEnv();
        self::assertSame(1, count(array_filter($modx->followers, fn($f) => $f->get('user') === self::CAROL)));
    }

    /** 5.1 */
    public function test_actor_delete_bob_inbound_rows_gone(): void
    {
        [$modx] = $this->deletedActorEnv();
        self::assertSame(0, count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === self::BOB)));
    }

    /** 5.1 */
    public function test_actor_delete_carol_inbound_row_kept(): void
    {
        [$modx] = $this->deletedActorEnv();
        self::assertSame(1, count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === self::CAROL)));
    }

    /** 5.2 — one actor cannot delete another's account */
    public function test_cross_actor_delete_status_200(): void
    {
        [$resp] = $this->crossActorDeleteEnv();
        self::assertSame(200, $resp->getStatusCode());
    }

    /** 5.2 */
    public function test_cross_actor_delete_success_false(): void
    {
        [$resp] = $this->crossActorDeleteEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 5.2 */
    public function test_cross_actor_delete_carol_rows_kept(): void
    {
        [$resp, $modx] = $this->crossActorDeleteEnv();
        self::assertSame([1, 1], [count($modx->followers), count($modx->inbounds)]);
    }

    /** 5.2 */
    public function test_cross_actor_delete_warn_logged(): void
    {
        [$resp, $modx] = $this->crossActorDeleteEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'cannot delete'));
    }

    /** @return array{0: Response, 1: QueryApplyingModx} bob deleting carol's account */
    private function crossActorDeleteEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        self::addFollowerRow($modx, 1, self::CAROL);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Like', 'target' => self::POST7, 'payload' => '{}', 'id' => 503]);
        $deleteCarolAsBob = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#delete2', 'type' => 'Delete', 'actor' => self::BOB, 'object' => self::CAROL];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $deleteCarolAsBob, $bobKeys));
        return [$resp, $modx];
    }

    /** 5.3 — Delete of a remote post URI removes the retracted replies of that actor */
    public function test_post_delete_202(): void
    {
        [, $resp] = $this->deletedReplyEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 5.3 */
    public function test_post_delete_bob_reply_removed(): void
    {
        [$modx, $resp, $bobReply] = $this->deletedReplyEnv();
        self::assertSame(0, count(array_filter($modx->inbounds, fn($r) => $r === $bobReply)));
    }

    /** 5.3 */
    public function test_post_delete_carol_reply_kept(): void
    {
        [$modx, $resp, , $carolReply] = $this->deletedReplyEnv();
        self::assertSame(1, count(array_filter($modx->inbounds, fn($r) => $r === $carolReply)));
    }

    /** @return array{0: QueryApplyingModx, 1: Response, 2: FakeInbound, 3: FakeInbound} the retracted bob reply deleted */
    private function deletedReplyEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $bobReply = self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Create', 'remoteid' => self::CREATE_URI, 'target' => self::REPLY_URI, 'resource' => 42, 'payload' => '{}', 'id' => 510]);
        $carolReply = self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Create', 'remoteid' => self::CAROL . '/statuses/202/activity', 'target' => self::CAROL . '/statuses/202', 'resource' => 42, 'payload' => '{}', 'id' => 511]);
        $deleteReply = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#delete3', 'type' => 'Delete', 'actor' => self::BOB, 'object' => self::REPLY_URI];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $deleteReply, $bobKeys));
        return [$modx, $resp, $bobReply, $carolReply];
    }

    /** 5.4 — Delete matched by the Create activity id (remoteid) */
    public function test_delete_by_activity_id_202(): void
    {
        [, $resp] = $this->deletedByActivityIdEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 5.4 */
    public function test_delete_by_activity_id_row_removed(): void
    {
        [$modx, $resp, $bobReply2] = $this->deletedByActivityIdEnv();
        self::assertSame(0, count(array_filter($modx->inbounds, fn($r) => $r === $bobReply2)));
    }

    /** @return array{0: QueryApplyingModx, 1: Response, 2: FakeInbound} the Create-activity-id delete delivered */
    private function deletedByActivityIdEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $bobReply2 = self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Create', 'remoteid' => self::CREATE_URI, 'target' => self::REPLY_URI, 'resource' => 42, 'payload' => '{}', 'id' => 512]);
        $delete = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#delete4', 'type' => 'Delete', 'actor' => self::BOB, 'object' => self::CREATE_URI];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $delete, $bobKeys));
        return [$modx, $resp, $bobReply2];
    }

    /** 5.5 — Mastodon-style /users/{name} actor URI detected by pattern */
    public function test_mastodon_actor_delete_202(): void
    {
        [, $resp] = $this->deletedMastodonActorEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 5.5 */
    public function test_mastodon_actor_delete_follower_gone(): void
    {
        [$modx] = $this->deletedMastodonActorEnv();
        self::assertSame(0, count(array_filter($modx->followers, fn($f) => $f->get('user') === self::GINA)));
    }

    /** 5.5 */
    public function test_mastodon_actor_delete_inbound_gone(): void
    {
        [$modx] = $this->deletedMastodonActorEnv();
        self::assertSame(0, count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === self::GINA)));
    }

    /** @return array{0: QueryApplyingModx, 1: Response} the gina actor-delete delivered */
    private function deletedMastodonActorEnv(): array
    {
        $ginaKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::remoteActorDoc($ginaKeys, self::GINA, self::GINA . '/inbox'))]);
        self::addFollowerRow($modx, 1, self::GINA);
        self::addInboundRow($modx, ['actor' => self::GINA, 'type' => 'Like', 'target' => self::POST7, 'payload' => '{}', 'id' => 513]);
        $delete = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::GINA . '#delete', 'type' => 'Delete', 'actor' => self::GINA, 'object' => self::GINA];
        $resp = $inbox->post(self::likePost(self::INBOX_URL, $delete, $ginaKeys));
        return [$modx, $resp];
    }

    // --- 6. ignored activity types ------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: Response, 3: Response} the Accept and the Update delivered (both ignored) */
    private function ignoredTypesEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $accept = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#accept', 'type' => 'Accept', 'actor' => self::BOB, 'object' => ['type' => 'Follow', 'actor' => self::OWNER, 'object' => self::BOB]];
        $acceptResp = $inbox->post(self::likePost(self::INBOX_URL, $accept, $bobKeys));
        $update = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '/statuses/101/activity', 'type' => 'Update', 'actor' => self::BOB, 'object' => self::REPLY_URI];
        $updateResp = $inbox->post(self::likePost(self::INBOX_URL, $update, $bobKeys));
        return [$modx, $inbox, $acceptResp, $updateResp];
    }

    /** 6.1 */
    public function test_accept_type_status_200(): void
    {
        [, , $resp] = $this->ignoredTypesEnv();
        self::assertSame(200, $resp->getStatusCode());
    }

    /** 6.1 */
    public function test_accept_type_success_false(): void
    {
        [, , $resp] = $this->ignoredTypesEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 6.1 */
    public function test_accept_type_no_rows(): void
    {
        [$modx] = $this->ignoredTypesEnv();
        self::assertSame(0, count($modx->inbounds));
    }

    /** 6.1 */
    public function test_accept_type_info_logged(): void
    {
        [$modx] = $this->ignoredTypesEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'unhandled activity type Accept'));
    }

    /** 6.2 */
    public function test_update_type_status_200(): void
    {
        [, , , $resp] = $this->ignoredTypesEnv();
        self::assertSame(200, $resp->getStatusCode());
    }

    /** 6.2 */
    public function test_update_type_success_false(): void
    {
        [, , , $resp] = $this->ignoredTypesEnv();
        self::assertFalse(self::bodyOf($resp)['success']);
    }

    /** 6.2 */
    public function test_update_type_no_rows(): void
    {
        [$modx] = $this->ignoredTypesEnv();
        self::assertSame(0, count($modx->inbounds));
    }

    // --- 7. GET inbox collections --------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Inbox} the four stored rows of the collections section */
    private function collectionsEnv(): array
    {
        [$modx, $inbox] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => json_encode(self::LIKE), 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Create', 'remoteid' => self::CAROL . '/statuses/202/activity', 'target' => self::CAROL . '/statuses/202', 'resource' => 42, 'payload' => json_encode(['id' => self::CAROL . '/statuses/202/activity', 'type' => 'Create', 'actor' => self::CAROL, 'object' => ['id' => self::CAROL . '/statuses/202']]), 'createdon' => 200]);
        self::addInboundRow($modx, ['actor' => self::ERIN, 'type' => 'Like', 'remoteid' => self::ERIN . '#likes/1', 'target' => self::OWNER, 'resource' => null, 'payload' => json_encode(['id' => self::ERIN . '#likes/1', 'type' => 'Like', 'actor' => self::ERIN, 'object' => self::OWNER]), 'createdon' => 300]);
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/9', 'target' => self::POST8, 'resource' => 43, 'payload' => '{}', 'createdon' => 400]);
        return [$modx, $inbox];
    }

    /** 7.1 — personal inbox head */
    public function test_personal_head_type(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame('OrderedCollection', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['type']);
    }

    /** 7.1 */
    public function test_personal_head_total(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame(2, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['totalItems']);
    }

    /** 7.1 */
    public function test_personal_head_id(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame(self::OWNER . '/inbox', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['id']);
    }

    /** 7.1 */
    public function test_personal_head_first_link(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame(self::OWNER . '/inbox?page=1', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL)))['first']);
    }

    /** 7.1 */
    public function test_personal_head_no_items(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertArrayNotHasKey('orderedItems', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL))));
    }

    /** 7.2 — personal inbox page 1 */
    public function test_personal_page_type(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame('OrderedCollectionPage', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['type']);
    }

    /** 7.2 */
    public function test_personal_page_id_includes_page(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame(self::OWNER . '/inbox?page=1', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['id']);
    }

    /** 7.2 */
    public function test_personal_page_part_of(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertSame(self::OWNER . '/inbox', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['partOf']);
    }

    /** 7.2 */
    public function test_personal_page_item_order_createdon_desc(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $page = self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)));
        self::assertSame(
            [self::CAROL . '/statuses/202/activity', self::BOB . '#likes/1'],
            array_column($page['orderedItems'], 'id'),
        );
    }

    /** 7.2 */
    public function test_personal_page_compact_item_shape(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $page = self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)));
        self::assertSame(
            ['id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7],
            $page['orderedItems'][1],
        );
    }

    /** 7.2 */
    public function test_personal_page_no_next(): void
    {
        [, $inbox] = $this->collectionsEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1))));
    }

    /** 7.3 — the other actor's personal inbox only shows their rows */
    public function test_dave_inbox_total(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $resp = $inbox->get(self::getInboxRequest('https://social.mysite.tld/activitypub/users/dave/inbox', 'dave'));
        self::assertSame(1, self::bodyOf($resp)['totalItems']);
    }

    /** 7.4 — shared inbox shows every visible target */
    public function test_shared_inbox_total(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $resp = $inbox->get(self::getInboxRequest('https://social.mysite.tld/activitypub/inbox', null));
        self::assertSame(3, self::bodyOf($resp)['totalItems']);
    }

    /** 7.4 */
    public function test_shared_inbox_id(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $resp = $inbox->get(self::getInboxRequest('https://social.mysite.tld/activitypub/inbox', null));
        self::assertSame('https://social.mysite.tld/activitypub/inbox', self::bodyOf($resp)['id']);
    }

    /** 7.5 */
    public function test_shared_inbox_order(): void
    {
        [, $inbox] = $this->collectionsEnv();
        $resp = $inbox->get(self::getInboxRequest('https://social.mysite.tld/activitypub/inbox', null, 1));
        self::assertSame(
            [self::BOB . '#likes/9', self::CAROL . '/statuses/202/activity', self::BOB . '#likes/1'],
            array_column(self::bodyOf($resp)['orderedItems'], 'id'),
        );
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox} twelve rows to page through */
    private function pagingEnv(): array
    {
        [$modx, $inbox] = self::env();
        for ($i = 1; $i <= 12; $i++) {
            self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/' . $i, 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => $i]);
        }
        return [$modx, $inbox];
    }

    /** 7.6 */
    public function test_paging_page1_total(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(12, self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['totalItems']);
    }

    /** 7.6 */
    public function test_paging_page1_item_count(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(10, count(self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['orderedItems']));
    }

    /** 7.6 */
    public function test_paging_page1_next_link(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(self::OWNER . '/inbox?page=2', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1)))['next']);
    }

    /** 7.6 */
    public function test_paging_page1_no_prev(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertArrayNotHasKey('prev', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1))));
    }

    /** 7.6 */
    public function test_paging_page2_item_count(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(2, count(self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 2)))['orderedItems']));
    }

    /** 7.6 */
    public function test_paging_page2_prev_link(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(self::OWNER . '/inbox?page=1', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 2)))['prev']);
    }

    /** 7.6 */
    public function test_paging_page2_no_next(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 2))));
    }

    /** 7.6 */
    public function test_paging_page2_newest_first(): void
    {
        [, $inbox] = $this->pagingEnv();
        self::assertSame(self::BOB . '#likes/2', self::bodyOf($inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 2)))['orderedItems'][0]['id']);
    }

    /** 7.7 — unknown actor -> 404 */
    public function test_unknown_actor_inbox_404(): void
    {
        [, $inbox] = self::env();
        try {
            $inbox->get(self::getInboxRequest('https://social.mysite.tld/activitypub/users/ghost/inbox', 'ghost'));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    /** 7.8 — undecodable payload falls back to the row columns and warns */
    public function test_undecodable_payload_fallback_item(): void
    {
        [$modx, $resp] = $this->undecodablePayloadEnv();
        $item = self::bodyOf($resp)['orderedItems'][0];
        self::assertSame(
            ['id' => self::BOB . '#likes/7', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7],
            $item,
        );
    }

    /** 7.8 */
    public function test_undecodable_payload_warn(): void
    {
        [$modx] = $this->undecodablePayloadEnv();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'does not decode'));
    }

    /** @return array{0: QueryApplyingModx, 1: Response} the GET over a row whose payload does not decode */
    private function undecodablePayloadEnv(): array
    {
        [$modx, $inbox] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/7', 'target' => self::POST7, 'resource' => 42, 'payload' => 'not-json{', 'createdon' => 100]);
        $resp = $inbox->get(self::getInboxRequest(self::INBOX_URL, 'alice', 1));
        return [$modx, $resp];
    }

    // --- 8. caching -----------------------------------------------------------

    /** 8.1 — key cache: second verification succeeds without any HTTP */
    public function test_key_cache_first_post_202(): void
    {
        [, , , , , $resp] = $this->keyCacheEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 8.1 */
    public function test_key_cache_second_post_202(): void
    {
        [$modx, , , , $resp2] = $this->keyCacheEnv();
        self::assertSame(202, $resp2->getStatusCode());
    }

    /** 8.1 */
    public function test_key_cache_second_row_stored(): void
    {
        [$modx, , , , $resp2] = $this->keyCacheEnv();
        self::assertSame(2, count($modx->inbounds));
    }

    /** 8.1 */
    public function test_key_cache_zero_http_on_second_post(): void
    {
        [$modx, , $log2, , $resp2] = $this->keyCacheEnv();
        self::assertSame(0, count($log2->all()));
    }

    /** 8.1 */
    public function test_key_cache_written_once(): void
    {
        [$modx, , , $cache] = $this->keyCacheEnv();
        // the rate counter also writes; only the key document itself counts here
        $keyWrites = array_filter(array_keys($cache->store), fn($key) => str_starts_with($key, 'keys/'));
        self::assertCount(1, $keyWrites);
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog, 3: FakeCacheManager, 4: Response, 5: Response} the second like posted over the cached key */
    private function keyCacheEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, , $cache] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $resp = $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        // fresh transport that would fail if the key were fetched again
        $log2 = new RequestLog();
        $failing = Http::client([new Response(500)], $log2);
        $inbox2 = new Inbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), $failing, new HttpFactory());
        $like2 = self::LIKE;
        $like2['id'] = self::BOB . '#likes/55';
        $like2['object'] = self::POST8; // different target so the dedupe does not swallow it
        $resp2 = $inbox2->post(self::likePost(self::INBOX_URL, $like2, $bobKeys));
        return [$modx, $inbox, $log2, $cache, $resp2, $resp];
    }

    /** 8.2 — actor cache: second fetchActor is served with zero HTTP */
    public function test_actor_cache_both_fetches_equal(): void
    {
        [$first, $second] = $this->actorCacheEnv();
        self::assertSame($first, $second);
    }

    /** 8.2 */
    public function test_actor_cache_exactly_one_http(): void
    {
        [, , , $log] = $this->actorCacheEnv();
        self::assertSame(1, count($log->all()));
    }

    /** 8.2 */
    public function test_actor_cache_doc_cached(): void
    {
        [, , $modx] = $this->actorCacheEnv();
        self::assertSame(self::BOB, $modx->cacheManager->store['actors/' . md5(self::BOB)]['id']);
    }

    /** @return array{0: array|null, 1: array|null, 2: QueryApplyingModx, 3: RequestLog} two fetches of the same actor doc */
    private function actorCacheEnv(): array
    {
        $bobKeys = Keys::generate();
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $delivery = new Delivery($modx, Http::client([Http::jsonResponse(self::bobDoc($bobKeys))], $log));
        $first = $delivery->fetchActor(self::BOB);
        $second = $delivery->fetchActor(self::BOB);
        return [$first, $second, $modx, $log];
    }

    /** 8.3 — cache write failures never break the inbox */
    public function test_cache_failure_post_still_202(): void
    {
        [, $resp] = $this->cacheFailureEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 8.3 */
    public function test_cache_failure_row_still_stored(): void
    {
        [$modx, $resp] = $this->cacheFailureEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** @return array{0: QueryApplyingModx, 1: Response} the like posted while the cache backend is down */
    private function cacheFailureEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, , $cache] = self::env([Http::jsonResponse(self::bobDoc($bobKeys))]);
        $cache->explode = true;
        $resp = $inbox->post(self::likePost(self::INBOX_URL, self::LIKE, $bobKeys));
        return [$modx, $resp];
    }

    // --- 9. TargetResolver -----------------------------------------------------

    /** @return array{0: TargetResolver, 1: FakeModx} the resolver over alice's stored post 7 */
    private function resolverEnv(): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        self::addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1]);
        self::addResourceRow($modx, 42);
        return [new TargetResolver($modx, '/activitypub'), $modx];
    }

    /** 9.1 */
    public function test_resolver_owner_uri(): void
    {
        [$resolver, $modx] = $this->resolverEnv();
        self::assertSame(self::OWNER, $resolver->ownerUri($modx->actors[0]));
    }

    /** 9.2 */
    public function test_resolver_post_uri_resolves(): void
    {
        [$resolver] = $this->resolverEnv();
        $resolved = $resolver->resolve(self::POST7);
        self::assertSame([7, 42], $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')]);
    }

    /** 9.3 */
    public function test_resolver_activity_uri_resolves(): void
    {
        [$resolver] = $this->resolverEnv();
        $resolved = $resolver->resolve(self::POST7 . '/activity');
        self::assertSame(7, $resolved === null ? null : $resolved['activity']->get('id'));
    }

    /** 9.4 */
    public function test_resolver_remote_uri_null(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve(self::REPLY_URI));
    }

    /** 9.5 */
    public function test_resolver_other_site_null(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve('https://other.example/activitypub/users/alice/posts/7'));
    }

    /** 9.6 */
    public function test_resolver_unknown_username_null(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve('https://social.mysite.tld/activitypub/users/ghost/posts/7'));
    }

    /** 9.7 */
    public function test_resolver_unknown_post_null(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve('https://social.mysite.tld/activitypub/users/alice/posts/999'));
    }

    /** 9.8 */
    public function test_resolver_wrong_actor_null(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve('https://social.mysite.tld/activitypub/users/dave/posts/7'));
    }

    /** 9.9 */
    public function test_resolver_owner_uri_is_not_a_post(): void
    {
        [$resolver] = $this->resolverEnv();
        self::assertNull($resolver->resolve(self::OWNER));
    }
}
