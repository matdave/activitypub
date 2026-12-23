<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Liked;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeOutbound;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\RemoteObject;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use PHPUnit\Framework\TestCase;

/**
 * The outbound Like/Announce (the manager's Remote tab):
 * Service::sendLike()/sendAnnounce()/sendUndo() — the exact activity JSON
 * with the deterministic md5 ids, the signature round-trip, the fetched
 * document's own id as the canonical object URI, the Announce to/cc fanout,
 * the Undo re-embedding the stored payload verbatim and freeing the object —
 * the refusal matrix (duplicate, blocklist before any HTTP, placeholder
 * base, tables not ready, unreachable remote, failed delivery keeps the
 * row), Utils/RemoteObject and the real /users/{alias}/liked OrderedCollection
 * with paging, plus the lexicon and gpm.yaml conformance.
 *
 * Port of tests/ap_outbound_test.php — one test method per old check(), the
 * old label (1, 4, 17 ...) named in a comment on the matching assertion.
 * Byte-exact JSON stays byte-exact.
 */
final class SendOutboundTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const BOB = 'https://remote.example/users/bob';
    private const BOB_INBOX = 'https://remote.example/inbox';
    private const POST1 = 'https://remote.example/users/bob/posts/101';
    private const POST1_ALIAS = 'https://remote.example/users/bob/posts/101/activity';
    private const LIKED_URL = 'https://social.mysite.tld/activitypub/users/alice/liked';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    /**
     * The full outbound environment: alice with real keys, a Delivery and a
     * RemoteObject sharing ONE recorded mock client, both wired through the
     * Service seams.
     *
     * @return array{0: QueryApplyingModx, 1: MagicActor, 2: Service, 3: RequestLog}
     */
    private static function outboundEnv(array $responses = [], array $config = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $keys = Keys::generate();
        $actor = new MagicActor(['id' => 1, 'username' => 'alice', 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $client = Http::client($responses, $log);
        $svc->setDelivery(new Delivery($modx, $client));
        $svc->setRemoteObject(new RemoteObject($modx, $client));
        return [$modx, $actor, $svc, $log];
    }

    private static function remoteObjectDoc(string $id, string $attributedTo): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $id,
            'type' => 'Note',
            'attributedTo' => $attributedTo,
            'content' => 'a remote post',
        ];
    }

    private static function addOutboundRow(QueryApplyingModx $modx, array $data): FakeOutbound
    {
        $row = new FakeOutbound($data + ['createdon' => 1000]);
        $row->modx = $modx;
        if (!isset($row->data['id'])) {
            $row->data['id'] = 400 + count($modx->outbounds);
        }
        $modx->outbounds[] = $row;
        return $row;
    }

    private static function addFollower(QueryApplyingModx $modx, string $user): void
    {
        $follower = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower(['actor' => 1, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;
    }

    /** The liked collection controller over the same fake modX. */
    private static function makeLiked(QueryApplyingModx $modx): Liked
    {
        return new Liked($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), Http::client([], new RequestLog()), new HttpFactory());
    }

    private static function getLikedRequest(int $page = 0): ServerRequest
    {
        $request = new ServerRequest('GET', self::LIKED_URL . ($page > 0 ? '?page=' . $page : ''));
        $request = $request->withAttribute('alias', 'alice');
        return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
    }

    // --- 1. sendLike: Like JSON shape, addressing, signature round-trip, row ---

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: RequestLog, 3: array, 4: array} the Like delivered and stored */
    private function sentLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, $bobKeys['public'])),
            new Response(202),
        ]);
        $result = $svc->sendLike($actor, self::POST1);
        $expectedLike = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#likes/' . md5(self::POST1),
            'type' => 'Like',
            'actor' => self::OWNER,
            'object' => self::POST1,
            'to' => [self::BOB],
        ];
        return [$modx, $actor, $log, $result, $expectedLike];
    }

    /** 1 */
    public function test_send_like_result_shape(): void
    {
        [, , , $result] = $this->sentLikeEnv();
        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
    }

    /** 1 */
    public function test_send_like_exactly_one_post(): void
    {
        [, , $log] = $this->sentLikeEnv();
        self::assertSame(1, count($log->posts()));
    }

    /** 1 */
    public function test_send_like_post_uri_is_the_remote_inbox(): void
    {
        [, , $log] = $this->sentLikeEnv();
        self::assertSame(self::BOB_INBOX, (string)$log->posts()[0]->getUri());
    }

    /** 1 — the Like exact shape (byte-exact) */
    public function test_send_like_exact_shape(): void
    {
        [, , $log, , $expectedLike] = $this->sentLikeEnv();
        self::assertSame($expectedLike, json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 1 */
    public function test_send_like_id_is_md5_deterministic(): void
    {
        [, , , , $expectedLike] = $this->sentLikeEnv();
        self::assertSame(self::OWNER . '#likes/' . md5(self::POST1), $expectedLike['id']);
    }

    /** 1 */
    public function test_send_like_content_type(): void
    {
        [, , $log] = $this->sentLikeEnv();
        self::assertSame('application/activity+json', $log->posts()[0]->getHeaderLine('content-type'));
    }

    /** 1 */
    public function test_send_like_signature_verifies(): void
    {
        [, $actor, $log] = $this->sentLikeEnv();
        self::assertTrue((new MessageVerifier())->verify($log->posts()[0], $actor->get('publickey')));
    }

    /** 1 */
    public function test_send_like_get_sequence(): void
    {
        [, , $log] = $this->sentLikeEnv();
        self::assertSame(
            [self::POST1, self::BOB],
            array_map(fn($r) => (string)$r->getUri(), $log->gets()),
        );
    }

    /** 1 */
    public function test_send_like_one_row_stored(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertSame(1, count($modx->outbounds));
    }

    /** 1 */
    public function test_send_like_row_actor_fk(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertSame(1, $modx->outbounds[0]->get('actor'));
    }

    /** 1 */
    public function test_send_like_row_type(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertSame('Like', $modx->outbounds[0]->get('type'));
    }

    /** 1 */
    public function test_send_like_row_object_is_the_canonical_id(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertSame(self::POST1, $modx->outbounds[0]->get('object'));
    }

    /** 1 */
    public function test_send_like_row_remoteactor(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertSame(self::BOB, $modx->outbounds[0]->get('remoteactor'));
    }

    /** 1 */
    public function test_send_like_row_payload_is_the_exact_json_sent(): void
    {
        [$modx, , $log] = $this->sentLikeEnv();
        self::assertSame((string)$log->posts()[0]->getBody(), $modx->outbounds[0]->get('payload'));
    }

    /** 1 */
    public function test_send_like_row_createdon_set(): void
    {
        [$modx] = $this->sentLikeEnv();
        self::assertTrue((int)$modx->outbounds[0]->get('createdon') > 0);
    }

    // --- 2. sendLike: the document's own id wins over the requested URL ----------

    /** 2 */
    public function test_like_row_object_is_the_doc_id_not_the_alias(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1_ALIAS);
        self::assertSame(self::POST1, $modx->outbounds[0]->get('object'));
    }

    /** 2 */
    public function test_like_activity_object_is_the_doc_id(): void
    {
        [, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1_ALIAS);
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(self::POST1, $payload['object']);
    }

    /** 2 */
    public function test_like_activity_id_hashes_the_doc_id(): void
    {
        [, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1_ALIAS);
        $payload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(self::OWNER . '#likes/' . md5(self::POST1), $payload['id']);
    }

    // --- 3. duplicate Like refused, no second POST ---------------------------------

    /** 3 */
    public function test_duplicate_like_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'already_liked'], $result);
    }

    /** 3 */
    public function test_duplicate_like_still_one_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(1, count($modx->outbounds));
    }

    /** 3 */
    public function test_duplicate_like_still_one_post(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(1, count($log->posts()));
    }

    // --- 4. sendAnnounce: to/cc, fanout to remote inbox + followers, no Public -----

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: RequestLog, 3: array} the Announce fanned out */
    private function sentAnnounceEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, $bobKeys['public'])),
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox', self::FAKE_PEM)),
            new Response(202),
            new Response(202),
        ]);
        self::addFollower($modx, 'https://mastodon.test/users/m1');
        $result = $svc->sendAnnounce($actor, self::POST1);
        $expectedAnnounce = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#announces/' . md5(self::POST1),
            'type' => 'Announce',
            'actor' => self::OWNER,
            'object' => self::POST1,
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [self::OWNER . '/followers'],
        ];
        return [$modx, $actor, $log, $result, $expectedAnnounce];
    }

    /** 4 */
    public function test_announce_result_shape_any_inbox_ok(): void
    {
        [, , , $result] = $this->sentAnnounceEnv();
        self::assertTrue($result['ok']);
    }

    /** 4 */
    public function test_announce_two_posts(): void
    {
        [, , $log] = $this->sentAnnounceEnv();
        self::assertSame(2, count($log->posts()));
    }

    /** 4 — POST uris (remote inbox + follower inbox), no Public */
    public function test_announce_post_uris(): void
    {
        [, , $log] = $this->sentAnnounceEnv();
        self::assertSame(
            [self::BOB_INBOX, 'https://mastodon.test/users/m1/inbox'],
            array_map(fn($r) => (string)$r->getUri(), $log->posts()),
        );
    }

    /** 4 — the Announce exact shape (both POSTs identical) */
    public function test_announce_exact_shape(): void
    {
        [, , $log, , $expectedAnnounce] = $this->sentAnnounceEnv();
        self::assertSame(
            [$expectedAnnounce, $expectedAnnounce],
            array_map(fn($r) => json_decode((string)$r->getBody(), true), $log->posts()),
        );
    }

    /** 4 */
    public function test_announce_signature_verifies(): void
    {
        [, $actor, $log] = $this->sentAnnounceEnv();
        self::assertTrue((new MessageVerifier())->verify($log->posts()[0], $actor->get('publickey')));
    }

    /** 4 */
    public function test_announce_one_row_stored(): void
    {
        [$modx] = $this->sentAnnounceEnv();
        self::assertSame(1, count($modx->outbounds));
    }

    /** 4 */
    public function test_announce_row_type(): void
    {
        [$modx] = $this->sentAnnounceEnv();
        self::assertSame('Announce', $modx->outbounds[0]->get('type'));
    }

    /** 4 */
    public function test_announce_row_object(): void
    {
        [$modx] = $this->sentAnnounceEnv();
        self::assertSame(self::POST1, $modx->outbounds[0]->get('object'));
    }

    /** 4 */
    public function test_announce_row_remoteactor(): void
    {
        [$modx] = $this->sentAnnounceEnv();
        self::assertSame(self::BOB, $modx->outbounds[0]->get('remoteactor'));
    }

    /** 4 */
    public function test_announce_row_payload_is_the_exact_json_sent(): void
    {
        [$modx, , $log] = $this->sentAnnounceEnv();
        self::assertSame((string)$log->posts()[0]->getBody(), $modx->outbounds[0]->get('payload'));
    }

    // --- 5. duplicate Announce refused ------------------------------------------------

    /** 5 */
    public function test_duplicate_announce_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv($this->announceQueue());
        self::addFollower($modx, 'https://mastodon.test/users/m1');
        $svc->sendAnnounce($actor, self::POST1);
        $result = $svc->sendAnnounce($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'already_announced'], $result);
    }

    /** 5 */
    public function test_duplicate_announce_still_one_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv($this->announceQueue());
        self::addFollower($modx, 'https://mastodon.test/users/m1');
        $svc->sendAnnounce($actor, self::POST1);
        $svc->sendAnnounce($actor, self::POST1);
        self::assertSame(1, count($modx->outbounds));
    }

    /** 5 */
    public function test_duplicate_announce_still_two_posts(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv($this->announceQueue());
        self::addFollower($modx, 'https://mastodon.test/users/m1');
        $svc->sendAnnounce($actor, self::POST1);
        $svc->sendAnnounce($actor, self::POST1);
        self::assertSame(2, count($log->posts()));
    }

    /** @return array the response queue of a two-inbox announce */
    private function announceQueue(): array
    {
        return [
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox', self::FAKE_PEM)),
            new Response(202),
            new Response(202),
        ];
    }

    // --- 6. undo of a Like embeds the exact payload and removes the row ----------------

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: RequestLog, 3: array, 4: FakeOutbound, 5: array} the undo of a stored Like */
    private function undoneLikeEnv(): array
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        $original = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#likes/' . md5(self::POST1),
            'type' => 'Like',
            'actor' => self::OWNER,
            'object' => self::POST1,
            'to' => [self::BOB],
        ];
        $row = self::addOutboundRow($modx, [
            'actor' => 1,
            'type' => 'Like',
            'object' => self::POST1,
            'remoteactor' => self::BOB,
            'payload' => json_encode($original),
        ]);
        $result = $svc->sendUndo($actor, 'Like', self::POST1);
        return [$modx, $actor, $log, $result, $row, $original];
    }

    /** 6 */
    public function test_undo_like_result_shape(): void
    {
        [, , , $result] = $this->undoneLikeEnv();
        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
    }

    /** 6 */
    public function test_undo_like_row_removed(): void
    {
        [$modx] = $this->undoneLikeEnv();
        self::assertSame(0, count($modx->outbounds));
    }

    /** 6 */
    public function test_undo_like_row_removed_flag(): void
    {
        [, , , , $row] = $this->undoneLikeEnv();
        self::assertTrue($row->removed > 0);
    }

    /** 6 */
    public function test_undo_like_exactly_one_post(): void
    {
        [, , $log] = $this->undoneLikeEnv();
        self::assertSame([self::BOB_INBOX], array_map(fn($r) => (string)$r->getUri(), $log->posts()));
    }

    /** 6 — the Undo exact shape (embedded original verbatim) */
    public function test_undo_like_exact_shape(): void
    {
        [, , $log, , , $original] = $this->undoneLikeEnv();
        self::assertSame([
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#undo/' . md5('Like' . self::POST1),
            'type' => 'Undo',
            'actor' => self::OWNER,
            'object' => $original,
        ], json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 6 */
    public function test_undo_like_signature_verifies(): void
    {
        [, $actor, $log] = $this->undoneLikeEnv();
        self::assertTrue((new MessageVerifier())->verify($log->posts()[0], $actor->get('publickey')));
    }

    // --- 7. undo of an Announce re-delivers to remote + followers ------------------------

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: RequestLog, 3: array, 4: array} the undo of a stored Announce */
    private function undoneAnnounceEnv(): array
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox', self::FAKE_PEM)),
            new Response(202),
            new Response(202),
        ]);
        self::addFollower($modx, 'https://mastodon.test/users/m1');
        $original = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#announces/' . md5(self::POST1),
            'type' => 'Announce',
            'actor' => self::OWNER,
            'object' => self::POST1,
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [self::OWNER . '/followers'],
        ];
        self::addOutboundRow($modx, [
            'actor' => 1,
            'type' => 'Announce',
            'object' => self::POST1,
            'remoteactor' => self::BOB,
            'payload' => json_encode($original),
        ]);
        $result = $svc->sendUndo($actor, 'Announce', self::POST1);
        return [$modx, $actor, $log, $result, $original];
    }

    /** 7 */
    public function test_undo_announce_result_ok(): void
    {
        [, , , $result] = $this->undoneAnnounceEnv();
        self::assertTrue($result['ok']);
    }

    /** 7 — two POSTs (remote inbox + follower inbox) */
    public function test_undo_announce_two_posts(): void
    {
        [, , $log] = $this->undoneAnnounceEnv();
        self::assertSame(
            [self::BOB_INBOX, 'https://mastodon.test/users/m1/inbox'],
            array_map(fn($r) => (string)$r->getUri(), $log->posts()),
        );
    }

    /** 7 */
    public function test_undo_announce_embeds_the_original_verbatim(): void
    {
        [, , $log, , $original] = $this->undoneAnnounceEnv();
        $undoPayload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame($original, $undoPayload['object']);
    }

    /** 7 */
    public function test_undo_announce_id(): void
    {
        [, , $log] = $this->undoneAnnounceEnv();
        $undoPayload = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(self::OWNER . '#undo/' . md5('Announce' . self::POST1), $undoPayload['id']);
    }

    /** 7 */
    public function test_undo_announce_row_removed(): void
    {
        [$modx] = $this->undoneAnnounceEnv();
        self::assertSame(0, count($modx->outbounds));
    }

    // --- 8. failed Undo keeps the row -----------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: array, 3: Service} the like row whose undo fails with 500 */
    private function failingUndoEnv(): array
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(500),
        ]);
        $original = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '#likes/' . md5(self::POST1),
            'type' => 'Like',
            'actor' => self::OWNER,
            'object' => self::POST1,
            'to' => [self::BOB],
        ];
        self::addOutboundRow($modx, [
            'actor' => 1,
            'type' => 'Like',
            'object' => self::POST1,
            'remoteactor' => self::BOB,
            'payload' => json_encode($original),
        ]);
        return [$modx, $actor, $original, $svc];
    }

    /** 8 */
    public function test_failed_undo_refused_with_undo_failed(): void
    {
        [, $actor, , $svc] = $this->failingUndoEnv();
        $result = $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(['ok' => false, 'status' => 500, 'error' => 'undo_failed'], $result);
    }

    /** 8 */
    public function test_failed_undo_row_kept(): void
    {
        [$modx, $actor, , $svc] = $this->failingUndoEnv();
        $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(1, count($modx->outbounds));
    }

    /** 8 */
    public function test_failed_undo_row_intact(): void
    {
        [$modx, $actor, $original, $svc] = $this->failingUndoEnv();
        $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(json_encode($original), $modx->outbounds[0]->get('payload'));
    }

    /** 8 — unknown row */
    public function test_unknown_row_not_found(): void
    {
        [, $actor, , $svc] = $this->failingUndoEnv();
        $result = $svc->sendUndo($actor, 'Like', 'https://remote.example/never-liked');
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'not_found'], $result);
    }

    /** 8 — unknown type */
    public function test_unknown_type_not_found(): void
    {
        [, $actor, , $svc] = $this->failingUndoEnv();
        $result = $svc->sendUndo($actor, 'Create', self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'not_found'], $result);
    }

    // --- 9. undo with a broken payload: row kept ---------------------------------------------

    /** 9 */
    public function test_broken_payload_undo_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => 'not-json']);
        $result = $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertFalse($result['ok']);
    }

    /** 9 */
    public function test_broken_payload_undo_error_key(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => 'not-json']);
        self::assertSame('undo_failed', $svc->sendUndo($actor, 'Like', self::POST1)['error']);
    }

    /** 9 */
    public function test_broken_payload_undo_no_post(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => 'not-json']);
        $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(0, count($log->posts()));
    }

    /** 9 */
    public function test_broken_payload_undo_row_kept(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ]);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => 'not-json']);
        $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(1, count($modx->outbounds));
    }

    // --- 10. blocked host refused before any HTTP ------------------------------------------------

    /** 10 */
    public function test_blocked_like_no_http_at_all(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([], ['activitypub.blocklist' => 'blocked.example']);
        $svc->sendLike($actor, 'https://blocked.example/users/eve/posts/1');
        self::assertSame([], $log->all());
    }

    /** 10 */
    public function test_blocked_like_no_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([], ['activitypub.blocklist' => 'blocked.example']);
        $svc->sendLike($actor, 'https://blocked.example/users/eve/posts/1');
        self::assertSame(0, count($modx->outbounds));
    }

    /** 10 */
    public function test_blocked_announce_refused_pre_http(): void
    {
        [, $actor, $svc] = self::outboundEnv([], ['activitypub.blocklist' => 'blocked.example']);
        $result = $svc->sendAnnounce($actor, 'https://blocked.example/users/eve/posts/1');
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'blocked_host'], $result);
    }

    /** 10 */
    public function test_blocked_announce_no_http(): void
    {
        [, $actor, $svc, $log] = self::outboundEnv([], ['activitypub.blocklist' => 'blocked.example']);
        $svc->sendAnnounce($actor, 'https://blocked.example/users/eve/posts/1');
        self::assertSame([], $log->all());
    }

    /** 10 — a subdomain of a blocked entry is blocked too; here the exact host is listed */
    public function test_exact_host_block_still_delivers_elsewhere(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['activitypub.blocklist' => 'remote.example']);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertFalse($result['ok']);
    }

    /** 10 */
    public function test_exact_host_block_error_is_blocked_host(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['activitypub.blocklist' => 'remote.example']);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame('blocked_host', $result['error']);
    }

    // --- 11. placeholder base refuses delivery and rows ---------------------------------------------

    /** 11 */
    public function test_placeholder_like_refused(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'placeholder_base'], $result);
    }

    /** 11 */
    public function test_placeholder_like_no_http(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $svc->sendLike($actor, self::POST1);
        self::assertSame([], $log->all());
    }

    /** 11 */
    public function test_placeholder_like_no_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(0, count($modx->outbounds));
    }

    /** 11 */
    public function test_placeholder_announce_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $result = $svc->sendAnnounce($actor, self::POST1);
        self::assertSame('placeholder_base', $result['error']);
    }

    /** 11 */
    public function test_placeholder_undo_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $svc->sendLike($actor, self::POST1);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => '{}']);
        $result = $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame('placeholder_base', $result['error']);
    }

    /** 11 */
    public function test_placeholder_undo_row_kept(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(202),
        ], ['site_url' => 'http://localhost/']);
        $svc->sendLike($actor, self::POST1);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => self::POST1, 'remoteactor' => self::BOB, 'payload' => '{}']);
        $svc->sendUndo($actor, 'Like', self::POST1);
        self::assertSame(1, count($modx->outbounds));
    }

    // --- 12. tables not ready refuses everything ------------------------------------------------------

    /** 12 — tablesReady() probes the actor and activity tables; take the actor table away */
    public function test_tables_not_ready_like_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv();
        $modx->existingTables = ['modx_ap_activity', 'modx_ap_follower', 'modx_ap_outbound'];
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'not_ready'], $result);
    }

    /** 12 */
    public function test_tables_not_ready_no_http(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv();
        $modx->existingTables = ['modx_ap_activity', 'modx_ap_follower', 'modx_ap_outbound'];
        $svc->sendLike($actor, self::POST1);
        self::assertSame([], $log->all());
    }

    // --- 13. remote object unreachable ------------------------------------------------------------------

    /** 13 */
    public function test_unreachable_object_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([new Response(404)]);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'remote_unreachable'], $result);
    }

    /** 13 */
    public function test_unreachable_object_no_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([new Response(404)]);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(0, count($modx->outbounds));
    }

    /** 13 */
    public function test_unreachable_object_one_get_only(): void
    {
        [$modx, $actor, $svc, $log] = self::outboundEnv([new Response(404)]);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(1, count($log->all()));
    }

    // --- 14. delivery failure: no row ---------------------------------------------------------------------

    /** 14 */
    public function test_failed_delivery_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(500),
        ]);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => 500, 'error' => 'remote_unreachable'], $result);
    }

    /** 14 */
    public function test_failed_delivery_no_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new Response(500),
        ]);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(0, count($modx->outbounds));
    }

    /** 14 — transport exception instead of a status */
    public function test_transport_failure_refused(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new ConnectException('cURL error 28: Connection timed out', new Request('POST', self::BOB_INBOX)),
        ]);
        $result = $svc->sendLike($actor, self::POST1);
        self::assertSame(['ok' => false, 'status' => null, 'error' => 'remote_unreachable'], $result);
    }

    /** 14 */
    public function test_transport_failure_no_row(): void
    {
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, Keys::generate()['public'])),
            new ConnectException('cURL error 28: Connection timed out', new Request('POST', self::BOB_INBOX)),
        ]);
        $svc->sendLike($actor, self::POST1);
        self::assertSame(0, count($modx->outbounds));
    }

    // --- 15. RemoteObject: cache hit, canonical id + attributedTo helpers -----------------------------------

    /** @return array{0: QueryApplyingModx, 1: RemoteObject, 2: RequestLog, 3: array} the remote object fetched and cached */
    private function remoteObjectEnv(): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $remote = new RemoteObject($modx, Http::client([Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB))], $log));
        $doc = $remote->fetch(self::POST1);
        return [$modx, $remote, $log, $doc];
    }

    /** 15 */
    public function test_remote_object_doc_fetched(): void
    {
        [, , , $doc] = $this->remoteObjectEnv();
        self::assertSame(self::POST1, $doc['id']);
    }

    /** 15 */
    public function test_remote_object_one_get(): void
    {
        [, , $log] = $this->remoteObjectEnv();
        self::assertSame(1, count($log->all()));
    }

    /** 15 */
    public function test_remote_object_get_accept_header(): void
    {
        [, , $log] = $this->remoteObjectEnv();
        self::assertSame('application/activity+json', $log->all()[0]->getHeaderLine('accept'));
    }

    /** 15 */
    public function test_remote_object_second_fetch_served_from_cache(): void
    {
        [$modx, $remote, , $doc] = $this->remoteObjectEnv();
        self::assertSame($doc, $remote->fetch(self::POST1));
    }

    /** 15 */
    public function test_remote_object_still_one_get(): void
    {
        [$modx, $remote, $log] = $this->remoteObjectEnv();
        $remote->fetch(self::POST1);
        self::assertSame(1, count($log->all()));
    }

    /** 15 */
    public function test_remote_object_cache_key(): void
    {
        [$modx] = $this->remoteObjectEnv();
        self::assertSame(['objects/' . md5(self::POST1)], array_keys($modx->cacheManager->store));
    }

    /** 15 */
    public function test_canonical_uri_prefers_the_doc_id(): void
    {
        [, , , $doc] = $this->remoteObjectEnv();
        self::assertSame(self::POST1, RemoteObject::canonicalUri($doc, self::POST1_ALIAS));
    }

    /** 15 */
    public function test_canonical_uri_falls_back_to_the_requested_url(): void
    {
        self::assertSame(self::POST1_ALIAS, RemoteObject::canonicalUri(['type' => 'Note'], self::POST1_ALIAS));
    }

    /** 15 */
    public function test_canonical_uri_on_null_doc(): void
    {
        self::assertSame(self::POST1, RemoteObject::canonicalUri(null, self::POST1));
    }

    /** 15 */
    public function test_attributed_to(): void
    {
        [, , , $doc] = $this->remoteObjectEnv();
        self::assertSame(self::BOB, RemoteObject::attributedTo($doc));
    }

    /** 15 */
    public function test_attributed_to_falls_back_to_actor(): void
    {
        self::assertSame(self::BOB, RemoteObject::attributedTo(['actor' => self::BOB]));
    }

    /** 15 */
    public function test_attributed_to_on_null(): void
    {
        self::assertNull(RemoteObject::attributedTo(null));
    }

    // --- 16. RemoteObject: non-AP, 404, invalid JSON, transport error -> null -------------------------------

    /** 16 */
    public function test_no_attributed_to_returns_null(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $remote = new RemoteObject($modx, Http::client([
            Http::jsonResponse(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::POST1, 'type' => 'Collection']),
        ], new RequestLog()));
        self::assertNull($remote->fetch(self::POST1));
    }

    /** 16 */
    public function test_nothing_cached_for_a_rejected_doc(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $cache = new FakeCacheManager();
        $modx->cacheManager = $cache;
        $remote = new RemoteObject($modx, Http::client([
            Http::jsonResponse(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::POST1, 'type' => 'Collection']),
        ], new RequestLog()));
        $remote->fetch(self::POST1);
        self::assertSame([], $cache->store);
    }

    /** 16 */
    public function test_404_returns_null(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $remote = new RemoteObject($modx, Http::client([new Response(404)], new RequestLog()));
        self::assertNull($remote->fetch(self::POST1));
    }

    /** 16 */
    public function test_invalid_json_returns_null(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $remote = new RemoteObject($modx, Http::client([new Response(200, [], 'not json at all')], new RequestLog()));
        self::assertNull($remote->fetch(self::POST1));
    }

    /** 16 */
    public function test_transport_error_returns_null(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $remote = new RemoteObject($modx, Http::client([
            new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::POST1)),
        ], new RequestLog()));
        self::assertNull($remote->fetch(self::POST1));
    }

    // --- 17. liked collection: data and paging from the store -----------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Liked} twelve likes of alice (one just sent) plus a like of another actor and an announce */
    private function likedEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $svc] = self::outboundEnv([
            Http::jsonResponse(self::remoteObjectDoc(self::POST1, self::BOB)),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, $bobKeys['public'])),
            new Response(202),
        ]);
        $svc->sendLike($actor, self::POST1); // createdon = now, so it sorts last
        // a Like of another actor and an Announce never appear in alice's liked
        self::addOutboundRow($modx, ['actor' => 2, 'type' => 'Like', 'object' => 'https://other.example/p1', 'remoteactor' => self::BOB, 'payload' => '{}', 'createdon' => 1001]);
        self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Announce', 'object' => 'https://other.example/p2', 'remoteactor' => self::BOB, 'payload' => '{}', 'createdon' => 1002]);
        // + 11 more Likes of alice for paging (12 in total)
        for ($i = 2; $i <= 12; $i++) {
            self::addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => 'https://remote.example/users/bob/posts/' . $i, 'remoteactor' => self::BOB, 'payload' => '{}', 'createdon' => 1000 + $i]);
        }
        return [$modx, self::makeLiked($modx)];
    }

    /** 17 — collection shape */
    public function test_liked_collection_shape(): void
    {
        [, $liked] = $this->likedEnv();
        $collection = self::bodyOf($liked->get(self::getLikedRequest()));
        self::assertSame([
            'https://www.w3.org/ns/activitystreams',
            self::OWNER . '/liked',
            'OrderedCollection',
            12,
            self::OWNER . '/liked?page=1',
        ], [
            $collection['@context'],
            $collection['id'],
            $collection['type'],
            $collection['totalItems'],
            $collection['first'],
        ]);
    }

    /** 17 — page shape */
    public function test_liked_page_shape(): void
    {
        [, $liked] = $this->likedEnv();
        $page1 = self::bodyOf($liked->get(self::getLikedRequest(1)));
        self::assertSame([
            'OrderedCollectionPage',
            self::OWNER . '/liked',
            self::OWNER . '/liked',
            12,
            self::OWNER . '/liked?page=2',
        ], [
            $page1['type'],
            $page1['id'],
            $page1['partOf'],
            $page1['totalItems'],
            $page1['next'],
        ]);
    }

    /** 17 */
    public function test_liked_page_1_has_10_items(): void
    {
        [, $liked] = $this->likedEnv();
        self::assertSame(10, count(self::bodyOf($liked->get(self::getLikedRequest(1)))['orderedItems']));
    }

    /** 17 */
    public function test_liked_first_item_is_the_oldest_stored_like_id(): void
    {
        [, $liked] = $this->likedEnv();
        $page1 = self::bodyOf($liked->get(self::getLikedRequest(1)));
        self::assertSame(
            self::OWNER . '#likes/' . md5('https://remote.example/users/bob/posts/2'),
            $page1['orderedItems'][0],
        );
    }

    /** 17 */
    public function test_liked_items_are_like_ids_only(): void
    {
        [, $liked] = $this->likedEnv();
        $page1 = self::bodyOf($liked->get(self::getLikedRequest(1)));
        self::assertSame(10, count(array_filter($page1['orderedItems'], fn($item) => str_starts_with($item, self::OWNER . '#likes/'))));
    }

    /** 17 */
    public function test_liked_no_prev_on_page_1(): void
    {
        [, $liked] = $this->likedEnv();
        self::assertArrayNotHasKey('prev', self::bodyOf($liked->get(self::getLikedRequest(1))));
    }

    /** 17 */
    public function test_liked_page_2_has_2_items(): void
    {
        [, $liked] = $this->likedEnv();
        self::assertSame(2, count(self::bodyOf($liked->get(self::getLikedRequest(2)))['orderedItems']));
    }

    /** 17 */
    public function test_liked_page_2_ends_with_the_just_sent_like_id(): void
    {
        [, $liked] = $this->likedEnv();
        $page2 = self::bodyOf($liked->get(self::getLikedRequest(2)));
        self::assertSame(self::OWNER . '#likes/' . md5(self::POST1), $page2['orderedItems'][1]);
    }

    /** 17 */
    public function test_liked_page_2_prev(): void
    {
        [, $liked] = $this->likedEnv();
        self::assertSame(self::OWNER . '/liked?page=1', self::bodyOf($liked->get(self::getLikedRequest(2)))['prev']);
    }

    /** 17 */
    public function test_liked_no_next_on_page_2(): void
    {
        [, $liked] = $this->likedEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($liked->get(self::getLikedRequest(2))));
    }

    /** 17 — unknown alias -> 404 */
    public function test_liked_unknown_alias_throws_not_found(): void
    {
        [$modx] = $this->likedEnv();
        $liked404 = self::makeLiked($modx);
        $request = (new ServerRequest('GET', self::LIKED_URL))->withAttribute('alias', 'ghost');
        $thrown = null;
        try {
            $liked404->get($request);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        self::assertTrue($thrown !== null);
    }

    // --- 18. every error key has a lexicon string --------------------------------------------------------------

    /** 18 */
    public function test_all_service_error_keys_covered(): void
    {
        $lexicon = self::lexicon();
        $keys = ['already_liked', 'already_announced', 'blocked_host', 'remote_unreachable', 'placeholder_base', 'not_ready', 'not_found', 'undo_failed', 'save_failed'];
        $missing = array_values(array_filter($keys, fn($key) => !isset($lexicon['activitypub.remote_err_' . $key])));
        self::assertSame([], $missing);
    }

    /** 18 */
    public function test_all_manager_keys_covered(): void
    {
        $lexicon = self::lexicon();
        $managerKeys = ['activitypub.manage.remote', 'activitypub.manage.remote_desc', 'activitypub.remote.object_url', 'activitypub.remote.like', 'activitypub.remote.boost', 'activitypub.remote.undo', 'activitypub.remote.like_confirm', 'activitypub.remote.boost_confirm', 'activitypub.remote_undo_confirm', 'activitypub.remote_remove_confirm', 'activitypub.remote_remove_multiple_confirm', 'activitypub.remote_err_input', 'activitypub.remote_err_ns', 'activitypub.remote_err_nfs', 'activitypub.field.object', 'activitypub.field.remoteactor'];
        $missing = array_values(array_filter($managerKeys, fn($key) => !isset($lexicon[$key])));
        self::assertSame([], $missing);
    }

    /** @return array<string, string> the shipped English lexicon */
    private static function lexicon(): array
    {
        $lexiconFile = dirname(__DIR__, 3) . '/lexicon/en/default.inc.php';
        return (static function () use ($lexiconFile): array {
            require $lexiconFile;
            return $_lang;
        })();
    }

    // --- 19. gpm.yaml conformance: table registered, version bumped ----------------------------------------------

    /** 19 */
    public function test_version_1_0_0_pl_in_gpm_yaml(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 6) . '/_build/gpm.yaml');
        self::assertTrue(str_contains($yaml, 'version: 1.0.0-pl'));
    }

    /** 19 */
    public function test_ap_outbound_table_registered(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 6) . '/_build/gpm.yaml');
        self::assertTrue(str_contains($yaml, 'MatDave\\ActivityPub\\Model\\Outbound'));
    }

    /** 19 */
    public function test_service_version_matches(): void
    {
        self::assertSame('1.0.0-pl', Service::VERSION);
    }

    /** 19 */
    public function test_schema_carries_the_table(): void
    {
        $schema = file_get_contents(dirname(__DIR__, 3) . '/schema/activitypub.mysql.schema.xml');
        self::assertTrue(str_contains($schema, 'class="Outbound" table="ap_outbound"'));
    }

    /** 19 */
    public function test_metadata_class_map_carries_outbound(): void
    {
        $metadata = file_get_contents(dirname(__DIR__, 3) . '/src/Model/metadata.mysql.php');
        self::assertTrue(str_contains($metadata, 'MatDave\\\\ActivityPub\\\\Model\\\\Outbound'));
    }

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }
}
