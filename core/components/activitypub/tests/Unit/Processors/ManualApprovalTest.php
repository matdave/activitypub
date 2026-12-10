<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\Processors;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Delivery;
use PHPUnit\Framework\TestCase;

/**
 * The manual-approval follow: with manuallyApprovesFollowers on, the inbox
 * stores the pending row (approved = 0, 202 success so the remote shows
 * "follow requested") and delivers nothing — repeats and a fresh Follow on
 * an already-approved row re-send nothing; with the flag off the immediate
 * signed Accept goes out unchanged; and the deferred Accept is driven
 * through the real Follower\UpdateFromGrid processor over the deployed
 * signed delivery with the transition-only approval: an unapprove federates
 * the signed Undo{Follow} and a re-approval re-sends the same Accept id.
 *
 * Port of tests/ap_manual_follow_test.php — one test method per old
 * check(), the old label (1, 2, 3, ...) named in a comment on the matching
 * assertion. Byte-exact JSON stays byte-exact: assertSame over the decoded
 * body, never a canonicalizing json assertion.
 */
final class ManualApprovalTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const LOCKED = 'https://social.mysite.tld/activitypub/users/locked';
    private const BOB = 'https://remote.example/bob';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const LOCKED_INBOX_URL = 'https://social.mysite.tld/activitypub/users/locked/inbox';

    private static function service(FakeModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        return $svc;
    }

    /** The inbox environment: stored actor, recorded client, real controller. */
    private static function inboxEnv(array $responses, array $keys, string $username, int $manual): array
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
        return [$modx, $actor, $inbox, $log];
    }

    private static function bobDoc(array $bobKeys): array
    {
        return Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']);
    }

    private static function lockedFollowRequest(array $bobKeys): \GuzzleHttp\Psr7\ServerRequest
    {
        return Signature::inboxRequest(
            self::LOCKED_INBOX_URL,
            Seeds::followActivity(self::BOB, self::LOCKED),
            self::BOB . '#main-key', $bobKeys['private'], 'locked',
        );
    }

    private static function ownerFollowRequest(array $bobKeys): \GuzzleHttp\Psr7\ServerRequest
    {
        return Signature::inboxRequest(
            self::INBOX_URL,
            Seeds::followActivity(self::BOB, self::OWNER),
            self::BOB . '#main-key', $bobKeys['private'], 'alice',
        );
    }

    /**
     * The locked-actor env with the first Follow already delivered. $docs is
     * the number of queued actor-document responses (each follow consumes
     * two: the key fetch and the actor fetch, the fake install caches
     * nothing).
     *
     * @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: array, 4: array}
     */
    private static function lockedInboxEnv(int $docs = 2): array
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $actor, $inbox, $log] = self::inboxEnv(
            array_fill(0, $docs, Http::jsonResponse($doc)),
            $aliceKeys, 'locked', 1,
        );
        $inbox->post(self::lockedFollowRequest($bobKeys));
        return [$modx, $inbox, $log, $bobKeys, $aliceKeys];
    }

    /**
     * The alice (auto-accept) env with the Follow already delivered.
     *
     * @return array{0: FakeModx, 1: Inbox, 2: RequestLog, 3: array, 4: array}
     */
    private static function aliceInboxEnv(): array
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $actor, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)],
            $aliceKeys, 'alice', 0,
        );
        $inbox->post(self::ownerFollowRequest($bobKeys));
        return [$modx, $inbox, $log, $bobKeys, $aliceKeys];
    }

    /**
     * Approve a row through the grid over the deployed signed delivery and
     * return the response; the second exchange is recorded into $log.
     */
    private static function approveViaGrid(FakeModx $modx, int $rowId, array $bobKeys, ?RequestLog &$log = null): array
    {
        $log = new RequestLog();
        $svc = self::service($modx);
        $svc->setDelivery(new Delivery($modx, Http::client([Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202)], $log)));
        $modx->services->items['activitypub'] = $svc;
        $modx->user = Seeds::user(1, 'manager');
        return Processors::runGrid($modx, ['id' => $rowId, 'approved' => true]);
    }

    /**
     * Wire the service of the section-6 state to a recorded delivery with
     * two fetch/POST pairs queued (the Undo and the fresh Accept).
     */
    private static function deliverableService(FakeModx $modx, array $bobKeys, RequestLog $log3): Service
    {
        $svc = self::service($modx);
        $svc->setDelivery(new Delivery($modx, Http::client([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
        ], $log3)));
        $modx->services->items['activitypub'] = $svc;
        $modx->user = Seeds::user(1, 'manager');
        return $svc;
    }

    /**
     * The section-6 state: the locked actor's row, grid-approved once, plus
     * the keys. The next grid call unapproves (the Undo) or re-approves.
     *
     * @return array{0: FakeModx, 1: FakeFollower, 2: array, 3: array}
     */
    private static function reapprovalEnv(): array
    {
        [$modx, $inbox, $log, $bobKeys, $aliceKeys] = self::lockedInboxEnv();
        $row = $modx->followers[0];
        self::approveViaGrid($modx, (int)$row->get('id'), $bobKeys);
        return [$modx, $row, $bobKeys, $aliceKeys];
    }

    // --- 1. flag on: follow stored pending, no Accept delivered ------------

    /** 1 */
    public function test_follow_is_answered_202(): void
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [, , $inbox] = self::inboxEnv([Http::jsonResponse($doc), Http::jsonResponse($doc)], $aliceKeys, 'locked', 1);
        $resp = $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 1 */
    public function test_follow_answers_success_true(): void
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [, , $inbox] = self::inboxEnv([Http::jsonResponse($doc), Http::jsonResponse($doc)], $aliceKeys, 'locked', 1);
        $resp = $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 1 */
    public function test_follow_stores_one_follower_row(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertSame(1, count($modx->followers));
    }

    /** 1 */
    public function test_pending_row_carries_the_follower_uri(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertSame(self::BOB, $modx->followers[0]->get('user'));
    }

    /** 1 */
    public function test_pending_row_points_at_the_local_actor(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertSame(1, $modx->followers[0]->get('actor'));
    }

    /** 1 */
    public function test_pending_row_stays_unapproved(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 1 */
    public function test_pending_row_carries_createdon(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertTrue((int)$modx->followers[0]->get('createdon') > 0);
    }

    /** 1 */
    public function test_pending_follow_delivers_nothing(): void
    {
        [, , $log] = self::lockedInboxEnv();
        self::assertSame(0, count($log->posts()));
    }

    /** 1 — both GETs went out (key + actor doc) */
    public function test_pending_follow_fetches_key_and_actor_doc(): void
    {
        [, , $log] = self::lockedInboxEnv();
        self::assertSame(2, count($log->gets()));
    }

    /** 1 */
    public function test_actor_fetch_signed_with_local_key(): void
    {
        [, , $log] = self::lockedInboxEnv();
        self::assertSame(self::LOCKED . '#main-key', $log->keyIdOf($log->gets()[1]));
    }

    /** 1 */
    public function test_pending_row_saved_exactly_once(): void
    {
        [$modx] = self::lockedInboxEnv();
        self::assertSame(1, $modx->followers[0]->saved);
    }

    // --- 2. flag off: Accept delivered immediately (unchanged) -------------

    /** 2 */
    public function test_auto_accept_answered_202(): void
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [, , $inbox] = self::inboxEnv([Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)], $aliceKeys, 'alice', 0);
        $resp = $inbox->post(self::ownerFollowRequest($bobKeys));
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 2 */
    public function test_auto_accept_answers_success_true(): void
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [, , $inbox] = self::inboxEnv([Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)], $aliceKeys, 'alice', 0);
        $resp = $inbox->post(self::ownerFollowRequest($bobKeys));
        self::assertTrue(json_decode((string)$resp->getBody(), true)['success']);
    }

    /** 2 */
    public function test_auto_accept_row_approved_1(): void
    {
        [$modx] = self::aliceInboxEnv();
        self::assertSame(1, $modx->followers[0]->get('approved'));
    }

    /** 2 */
    public function test_auto_accept_posts_exactly_once(): void
    {
        [, , $log] = self::aliceInboxEnv();
        self::assertSame(1, count($log->posts()));
    }

    /** 2 */
    public function test_accept_posted_to_follower_inbox(): void
    {
        [, , $log] = self::aliceInboxEnv();
        self::assertSame(self::BOB . '/inbox', (string)$log->posts()[0]->getUri());
    }

    /** 2 — the Accept exact shape (byte-exact: decoded equality, key order kept) */
    public function test_accept_exact_shape(): void
    {
        [, , $log] = self::aliceInboxEnv();
        self::assertSame(Seeds::expectedAccept(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 2 */
    public function test_accept_signature_verifies(): void
    {
        [, , $log, , $aliceKeys] = self::aliceInboxEnv();
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    // --- 3. flag on: repeat follow on a pending row delivers nothing -------

    /** 3 */
    public function test_repeat_follow_still_one_row(): void
    {
        [$modx, $inbox, , $bobKeys] = self::lockedInboxEnv(4);
        $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertSame(1, count($modx->followers));
    }

    /** 3 */
    public function test_repeat_follow_row_not_re_saved(): void
    {
        [$modx, $inbox, , $bobKeys] = self::lockedInboxEnv(4);
        $row = $modx->followers[0];
        $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertSame(1, $row->saved);
    }

    /** 3 */
    public function test_repeat_follow_row_kept_pending(): void
    {
        [$modx, $inbox, , $bobKeys] = self::lockedInboxEnv(4);
        $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 3 */
    public function test_repeat_follow_zero_posts_across_both(): void
    {
        [$modx, $inbox, $log, $bobKeys] = self::lockedInboxEnv(4);
        $inbox->post(self::lockedFollowRequest($bobKeys));
        self::assertSame(0, count($log->posts()));
    }

    // --- 4. flag on: follow on an already-approved row re-sends nothing ----

    /** @return array{0: FakeModx, 1: FakeFollower, 2: RequestLog} an already-approved row seeded, Follow posted on top */
    private static function approvedRowEnv(): array
    {
        $bobKeys = Keys::generate();
        $aliceKeys = Keys::generate();
        $doc = self::bobDoc($bobKeys);
        [$modx, $actor, $inbox, $log] = self::inboxEnv(
            [Http::jsonResponse($doc), Http::jsonResponse($doc)],
            $aliceKeys, 'locked', 1,
        );
        $row = new FakeFollower(['id' => 5, 'actor' => 1, 'user' => self::BOB, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
        $inbox->post(self::lockedFollowRequest($bobKeys));
        return [$modx, $row, $log];
    }

    /** 4 */
    public function test_follow_on_approved_row_still_one_row(): void
    {
        [$modx] = self::approvedRowEnv();
        self::assertSame(1, count($modx->followers));
    }

    /** 4 */
    public function test_follow_on_approved_row_untouched(): void
    {
        [, $row] = self::approvedRowEnv();
        self::assertSame(0, $row->saved);
    }

    /** 4 */
    public function test_follow_on_approved_row_stays_approved(): void
    {
        [, $row] = self::approvedRowEnv();
        self::assertSame(1, $row->get('approved'));
    }

    /** 4 — already accepted, no duplicate Accept */
    public function test_follow_on_approved_row_zero_posts(): void
    {
        [, , $log] = self::approvedRowEnv();
        self::assertSame(0, count($log->posts()));
    }

    // --- 5. deferred approval: the grid Accept goes out signed -------------

    /** @return array{0: FakeModx, 1: FakeFollower, 2: RequestLog, 3: array, 4: array} the pending row plus its inbox log */
    private static function pendingApprovalEnv(): array
    {
        [$modx, $inbox, $log, $bobKeys, $aliceKeys] = self::lockedInboxEnv();
        return [$modx, $modx->followers[0], $log, $bobKeys, $aliceKeys];
    }

    /** 5 — pending row stored, nothing delivered yet */
    public function test_pending_row_stored_nothing_delivered_yet(): void
    {
        [$modx, $row, $log] = self::pendingApprovalEnv();
        self::assertSame(0, $row->get('approved'));
        self::assertSame(0, count($log->posts()));
    }

    /** 5 */
    public function test_grid_approve_succeeds(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        $response = self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate());
        self::assertTrue($response['success']);
    }

    /** 5 */
    public function test_grid_approve_marks_row_approved(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate());
        self::assertSame(1, $row->get('approved'));
    }

    /** 5 */
    public function test_grid_approval_posts_exactly_once(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertSame(1, count($log->posts()));
    }

    /** 5 */
    public function test_grid_accept_posted_to_follower_inbox(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertSame(self::BOB . '/inbox', (string)$log->posts()[0]->getUri());
    }

    /** 5 — the Accept exact shape (byte-exact) */
    public function test_grid_accept_exact_shape(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertSame(Seeds::expectedAccept(self::BOB, self::LOCKED), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 5 */
    public function test_grid_accept_signature_verifies(): void
    {
        [$modx, $row, , , $aliceKeys] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    /** 5 — remote fetch signed with local key (deployed fetch path) */
    public function test_grid_remote_fetch_signed_with_local_key(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertSame(self::LOCKED . '#main-key', $log->keyIdOf($log->gets()[0]));
    }

    /** 5 */
    public function test_grid_approval_fetch_and_post_only(): void
    {
        [$modx, $row] = self::pendingApprovalEnv();
        self::approveViaGrid($modx, (int)$row->get('id'), Keys::generate(), $log);
        self::assertSame(2, count($log->all()));
    }

    // --- 6. approval idempotency: unapprove federates the Undo, re-approve a fresh Accept ---

    /** 6 */
    public function test_unapprove_succeeds(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        self::deliverableService($modx, $bobKeys, new RequestLog());
        $response = Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertTrue($response['success']);
    }

    /** 6 */
    public function test_unapprove_marks_row_unapproved(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        self::deliverableService($modx, $bobKeys, new RequestLog());
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertSame(0, $row->get('approved'));
    }

    /** 6 — exactly one POST (the Undo) */
    public function test_unapprove_posts_exactly_once(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertSame(1, count($log3->posts()));
    }

    /** 6 */
    public function test_undo_posted_to_follower_inbox(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertSame(self::BOB . '/inbox', (string)$log3->posts()[0]->getUri());
    }

    /** 6 — the Undo exact shape (byte-exact) */
    public function test_undo_exact_shape(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertSame(Seeds::expectedUndo(self::BOB, self::LOCKED), json_decode((string)$log3->posts()[0]->getBody(), true));
    }

    /** 6 */
    public function test_undo_signature_verifies(): void
    {
        [$modx, $row, $bobKeys, $aliceKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        self::assertTrue(Signature::verifies($log3->posts()[0], $aliceKeys['public']));
    }

    /** 6 */
    public function test_reapproval_marks_row_approved_again(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        self::deliverableService($modx, $bobKeys, new RequestLog());
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => true]);
        self::assertSame(1, $row->get('approved'));
    }

    /** 6 */
    public function test_reapproval_re_sends_the_accept(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => true]);
        self::assertSame(2, count($log3->posts()));
    }

    /** 6 — same activity id (idempotent for the remote) */
    public function test_reapproval_sends_the_same_activity_id(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => true]);
        self::assertSame(Seeds::expectedAccept(self::BOB, self::LOCKED)['id'], json_decode((string)$log3->posts()[1]->getBody(), true)['id']);
    }

    /** 6 */
    public function test_reapproval_same_inbox(): void
    {
        [$modx, $row, $bobKeys] = self::reapprovalEnv();
        $log3 = new RequestLog();
        self::deliverableService($modx, $bobKeys, $log3);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => false]);
        Processors::runGrid($modx, ['id' => $row->get('id'), 'approved' => true]);
        self::assertSame(self::BOB . '/inbox', (string)$log3->posts()[1]->getUri());
    }
}
