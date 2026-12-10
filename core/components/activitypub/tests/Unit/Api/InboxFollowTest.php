<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The inbox Follow/Accept and Undo handling: the row the Follow stores and
 * the signed Accept it answers with, the repeat/idempotency and spoofing
 * edges, the manual-approval deferral, and every Undo shape (embedded
 * Follow, plain URI, actor mismatch, non-Follow object, unknown follower).
 *
 * Port of the follow sections of tests/ap_phase3b_test.php (2-14) — one
 * test method per old check(), the old label (2, 3, ...) named in a
 * comment on the matching assertion. Byte-exact JSON stays byte-exact:
 * assertSame over the decoded body, never a canonicalizing json assertion.
 */
final class InboxFollowTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const LOCKED = 'https://social.mysite.tld/activitypub/users/locked';
    private const BOB = 'https://remote.example/bob';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const LOCKED_INBOX_URL = 'https://social.mysite.tld/activitypub/users/locked/inbox';

    /** The inbox environment: stored actor, recorded client, real controller. */
    private static function inboxEnv(array $responses, array $keys, string $username = 'alice', int $manual = 0): array
    {
        $log = new RequestLog();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $keys, $username, 1, $manual);
        $modx->actors[] = $actor;
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client($responses, $log),
            new HttpFactory(),
        );
        return [$modx, $inbox, $log];
    }

    /** A follow request as bob would deliver it to the given local inbox. */
    private static function followRequest(array $bobKeys, string $url, array $activity, ?string $alias = 'alice'): \GuzzleHttp\Psr7\ServerRequest
    {
        return Signature::inboxRequest($url, $activity, self::BOB . '#main-key', $bobKeys['private'], $alias);
    }

    /** The canonical alice Follow: object = the alice owner URI. */
    private static function ownerFollow(array $bobKeys): \GuzzleHttp\Psr7\ServerRequest
    {
        return self::followRequest($bobKeys, self::INBOX_URL, Seeds::followActivity(self::BOB, self::OWNER));
    }

    /** The remote actor document bob serves for his key and actor fetches. */
    private static function bobDoc(array $bobKeys): array
    {
        return Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']);
    }

    /** A stored approved follower row, as the undo tests seed it. */
    private static function addFollowerRow(FakeModx $modx, int $actorId, string $user): FakeFollower
    {
        $row = new FakeFollower(['actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $row->save();
        return $row;
    }

    // --- 2. follow flow: row created + exact Accept + signed reply -------

    /** 2 */
    public function test_follow_answers_success_true(): void
    {
        $resp = $this->deliveredFollow()[4];
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 2 */
    public function test_follow_stores_one_row(): void
    {
        [$modx] = $this->deliveredFollow();
        self::assertSame(1, count($modx->followers));
    }

    /** 2 */
    public function test_follow_row_actor_fk(): void
    {
        [$modx] = $this->deliveredFollow();
        self::assertSame(1, $modx->followers[0]->get('actor'));
    }

    /** 2 */
    public function test_follow_row_user(): void
    {
        [$modx] = $this->deliveredFollow();
        self::assertSame(self::BOB, $modx->followers[0]->get('user'));
    }

    /** 2 */
    public function test_follow_row_approved_auto(): void
    {
        [$modx] = $this->deliveredFollow();
        self::assertSame(1, $modx->followers[0]->get('approved'));
    }

    /** 2 */
    public function test_follow_row_createdon_set(): void
    {
        [$modx] = $this->deliveredFollow();
        self::assertTrue((int)$modx->followers[0]->get('createdon') > 0);
    }

    /** 2 */
    public function test_follow_exactly_one_post(): void
    {
        [, , $log] = $this->deliveredFollow();
        self::assertSame(1, count($log->posts()));
    }

    /** 2 — the Accept exact shape (byte-exact: decoded equality, key order kept) */
    public function test_accept_exact_shape(): void
    {
        [, , $log] = $this->deliveredFollow();
        self::assertSame(
            Seeds::expectedAccept(self::BOB, self::OWNER),
            json_decode((string)$log->posts()[0]->getBody(), true),
        );
    }

    /** 2 */
    public function test_accept_posted_to_follower_inbox(): void
    {
        [, , $log] = $this->deliveredFollow();
        self::assertSame(self::BOB . '/inbox', (string)$log->posts()[0]->getUri());
    }

    /** 2 */
    public function test_accept_content_type(): void
    {
        [, , $log] = $this->deliveredFollow();
        self::assertSame('application/activity+json', $log->posts()[0]->getHeaderLine('content-type'));
    }

    /** 2 */
    public function test_accept_signature_verifies(): void
    {
        [, , $log, $aliceKeys] = $this->deliveredFollow();
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: array, 4: ResponseInterface} the auto-accept follow already delivered */
    private function deliveredFollow(): array
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)],
            $aliceKeys,
        );
        $resp = $inbox->post(self::ownerFollow($bobKeys));
        return [$modx, $inbox, $log, $aliceKeys, $resp];
    }

    // --- 3. repeat follow: no duplicate row, Accept re-sent ----------------

    /** @return array{0: FakeModx, 1: FakeFollower, 2: RequestLog} the repeat-follow env (two exchanges recorded) */
    private function repeatFollowEnv(): array
    {
        $bobKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $inbox, $log] = self::inboxEnv([
            Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202),
            Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202),
        ], Keys::generate());
        $inbox->post(self::ownerFollow($bobKeys));
        $row = $modx->followers[0];
        $inbox->post(self::ownerFollow($bobKeys));
        return [$modx, $row, $log];
    }

    /** 3 */
    public function test_repeat_follow_still_one_row(): void
    {
        [$modx] = $this->repeatFollowEnv();
        self::assertSame(1, count($modx->followers));
    }

    /** 3 */
    public function test_repeat_follow_row_not_re_saved(): void
    {
        [, $row] = $this->repeatFollowEnv();
        self::assertSame(1, $row->saved);
    }

    /** 3 */
    public function test_repeat_follow_row_kept(): void
    {
        [$modx, $row] = $this->repeatFollowEnv();
        self::assertSame($modx->followers[0], $row);
    }

    /** 3 */
    public function test_repeat_follow_accept_resent(): void
    {
        [, , $log] = $this->repeatFollowEnv();
        self::assertSame(2, count($log->posts()));
    }

    // --- 4. unverified follow: no row --------------------------------------

    /** 4 */
    public function test_unverified_follow_success_false(): void
    {
        [$modx, $inbox] = $this->unverifiedFollowEnv();
        $resp = $inbox->post(self::ownerFollow(Keys::generate()));
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 4 */
    public function test_unverified_follow_no_row(): void
    {
        [$modx, $inbox] = $this->unverifiedFollowEnv();
        $inbox->post(self::ownerFollow(Keys::generate()));
        self::assertSame(0, count($modx->followers));
    }

    /** 4 */
    public function test_unverified_follow_no_accept_post(): void
    {
        [$modx, $inbox, $log] = $this->unverifiedFollowEnv();
        $inbox->post(self::ownerFollow(Keys::generate()));
        self::assertSame(0, count($log->posts()));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog} the env with only the key-fetch document queued */
    private function unverifiedFollowEnv(): array
    {
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse(self::bobDoc(Keys::generate()))],
            Keys::generate(),
        );
        return [$modx, $inbox, $log];
    }

    // --- 5. follow on manual-approval actor: approved 0 --------------------

    /** 5 */
    public function test_manual_follow_success_true(): void
    {
        [, , , $resp] = $this->manualFollowDelivered();
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 5 */
    public function test_manual_follow_row_approved_zero(): void
    {
        [$modx] = $this->manualFollowDelivered();
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 5 */
    public function test_manual_follow_row_user(): void
    {
        [$modx] = $this->manualFollowDelivered();
        self::assertSame(self::BOB, $modx->followers[0]->get('user'));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the locked-actor follow already delivered */
    private function manualFollowDelivered(): array
    {
        $bobKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)],
            Keys::generate(),
            'locked',
            1,
        );
        $resp = $inbox->post(
            self::followRequest($bobKeys, self::LOCKED_INBOX_URL, Seeds::followActivity(self::BOB, self::LOCKED), 'locked'),
        );
        return [$modx, $inbox, $log, $resp];
    }

    // --- 6. follow with embedded object, no route alias --------------------

    /** 6 */
    public function test_embedded_object_follow_success_true(): void
    {
        [, , , $resp] = $this->embeddedFollowDelivered();
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 6 */
    public function test_embedded_object_follow_row_actor_fk(): void
    {
        [$modx] = $this->embeddedFollowDelivered();
        self::assertSame(1, $modx->followers[0]->get('actor'));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the embedded-object follow already delivered (no route alias) */
    private function embeddedFollowDelivered(): array
    {
        $bobKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        $follow = Seeds::followActivity(self::BOB, self::OWNER);
        $follow['object'] = ['type' => 'Person', 'id' => self::OWNER];
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)],
            Keys::generate(),
        );
        $resp = $inbox->post(self::followRequest($bobKeys, self::INBOX_URL, $follow, null));
        return [$modx, $inbox, $log, $resp];
    }

    // --- 7. follow actor/document id mismatch: no row ----------------------

    /** 7 */
    public function test_spoofed_document_success_false(): void
    {
        [, , , $resp] = $this->spoofedFollowDelivered();
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 7 */
    public function test_spoofed_document_no_row(): void
    {
        [$modx] = $this->spoofedFollowDelivered();
        self::assertSame(0, count($modx->followers));
    }

    /** 7 */
    public function test_spoofed_document_warn_logged(): void
    {
        [$modx] = $this->spoofedFollowDelivered();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'does not match the fetched remote actor'));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the spoofed-id follow attempt */
    private function spoofedFollowDelivered(): array
    {
        $bobKeys = Keys::generate();
        // document claims a different id but still serves the key the request was signed with
        $spoofDoc = self::bobDoc($bobKeys);
        $spoofDoc['id'] = 'https://remote.example/other';
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($spoofDoc), Http::jsonResponse($spoofDoc)],
            Keys::generate(),
        );
        $resp = $inbox->post(self::ownerFollow($bobKeys));
        return [$modx, $inbox, $log, $resp];
    }

    // --- 8. follow when remote actor fetch fails: no row -------------------

    /** 8 */
    public function test_unfetchable_remote_success_false(): void
    {
        [, , , $resp] = $this->unfetchableRemoteDelivered();
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 8 */
    public function test_unfetchable_remote_no_row(): void
    {
        [$modx] = $this->unfetchableRemoteDelivered();
        self::assertSame(0, count($modx->followers));
    }

    /** 8 */
    public function test_unfetchable_remote_warn_logged(): void
    {
        [$modx] = $this->unfetchableRemoteDelivered();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'fetch of remote actor'));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the follow whose actor-doc fetch answers 500 */
    private function unfetchableRemoteDelivered(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse(self::bobDoc($bobKeys)), new Response(500)],
            Keys::generate(),
        );
        $resp = $inbox->post(self::ownerFollow($bobKeys));
        return [$modx, $inbox, $log, $resp];
    }

    // --- 9. follow for unknown local actor ---------------------------------

    /** 9 */
    public function test_unknown_actor_success_false(): void
    {
        [, , , $resp] = $this->unknownActorDelivered();
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 9 */
    public function test_unknown_actor_no_row(): void
    {
        [$modx] = $this->unknownActorDelivered();
        self::assertSame(0, count($modx->followers));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the follow addressed at the alias "ghost" */
    private function unknownActorDelivered(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::inboxEnv([Http::jsonResponse(self::bobDoc($bobKeys))], Keys::generate());
        $resp = $inbox->post(
            self::followRequest($bobKeys, self::INBOX_URL, Seeds::followActivity(self::BOB, self::OWNER), 'ghost'),
        );
        return [$modx, $inbox, $log, $resp];
    }

    // --- 10. undo with embedded Follow: row removed ------------------------

    /** 10 */
    public function test_undo_embedded_follow_success_true(): void
    {
        [, , , $resp] = $this->undoDelivered(self::undoActivity());
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 10 */
    public function test_undo_embedded_follow_row_removed(): void
    {
        [$modx] = $this->undoDelivered(self::undoActivity());
        self::assertSame(0, count($modx->followers));
    }

    // --- 11. undo with plain local-actor-URI object -------------------------

    /** 11 */
    public function test_undo_plain_object_success_true(): void
    {
        [, , , $resp] = $this->undoDelivered(self::undoActivity(['object' => self::OWNER]));
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 11 */
    public function test_undo_plain_object_row_removed(): void
    {
        [$modx] = $this->undoDelivered(self::undoActivity(['object' => self::OWNER]));
        self::assertSame(0, count($modx->followers));
    }

    // --- 12. undo actor mismatch: row kept ----------------------------------

    /** 12 */
    public function test_undo_actor_mismatch_success_false(): void
    {
        [, , , $resp] = $this->spoofedUndoDelivered();
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 12 */
    public function test_undo_actor_mismatch_row_kept(): void
    {
        [$modx, , , , $row] = $this->spoofedUndoDelivered();
        self::assertSame(1, count($modx->followers));
    }

    /** 12 */
    public function test_undo_actor_mismatch_row_not_removed(): void
    {
        [, , , , $row] = $this->spoofedUndoDelivered();
        self::assertSame(0, $row->removed);
    }

    // --- 13. undo of a non-Follow object: ignored ---------------------------

    /** 13 */
    public function test_undo_like_object_success_false(): void
    {
        [, , , $resp] = $this->undoDelivered($this->likeUndo());
        self::assertFalse(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 13 */
    public function test_undo_like_object_row_kept(): void
    {
        [, , , , $row] = $this->undoDelivered($this->likeUndo());
        self::assertSame(0, $row->removed);
    }

    /** 13 */
    public function test_undo_like_object_warn_logged(): void
    {
        [$modx] = $this->undoDelivered($this->likeUndo());
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'unhandled undo type Like'));
    }

    /** The undo that embeds a Like: nothing the undo handler retracts. */
    private function likeUndo(): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/1',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => ['type' => 'Like', 'actor' => self::BOB, 'object' => self::OWNER . '/posts/7'],
        ];
    }

    // --- 14. undo for unknown follower: idempotent success ------------------

    /** 14 */
    public function test_undo_unknown_follower_success_true(): void
    {
        [, , , $resp] = $this->undoWithoutRowDelivered();
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 14 */
    public function test_undo_unknown_follower_still_no_rows(): void
    {
        [$modx] = $this->undoWithoutRowDelivered();
        self::assertSame(0, count($modx->followers));
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface} the undo delivered with no follower row seeded */
    private function undoWithoutRowDelivered(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::inboxEnv([Http::jsonResponse(self::bobDoc($bobKeys))], Keys::generate());
        $resp = $inbox->post(self::followRequest($bobKeys, self::INBOX_URL, self::undoActivity()));
        return [$modx, $inbox, $log, $resp];
    }

    /** The canonical undo bob sends: the embedded Follow. */
    private static function undoActivity(array $overrides = []): array
    {
        return $overrides + [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/1',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => ['type' => 'Follow', 'actor' => self::BOB, 'object' => self::OWNER],
        ];
    }

    /**
     * The undo delivered: the env has the bob doc queued (the key fetch),
     * a follower row stored, and the undo posted.
     *
     * @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface, 4: FakeFollower}
     */
    private function undoDelivered(array $activity): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::inboxEnv([Http::jsonResponse(self::bobDoc($bobKeys))], Keys::generate());
        $row = self::addFollowerRow($modx, 1, self::BOB);
        $resp = $inbox->post(self::followRequest($bobKeys, self::INBOX_URL, $activity));
        return [$modx, $inbox, $log, $resp, $row];
    }

    /** @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: ResponseInterface, 4: FakeFollower} the spoofed undo delivered */
    private function spoofedUndoDelivered(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $log] = self::inboxEnv([Http::jsonResponse(self::bobDoc($bobKeys))], Keys::generate());
        $row = self::addFollowerRow($modx, 1, self::BOB);
        $spoof = self::undoActivity([
            'id' => self::BOB . '#undo/2',
            'object' => ['type' => 'Follow', 'actor' => 'https://remote.example/trudy', 'object' => self::OWNER],
        ]);
        $resp = $inbox->post(self::followRequest($bobKeys, self::INBOX_URL, $spoof));
        return [$modx, $inbox, $log, $resp, $row];
    }
}
