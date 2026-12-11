<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Processors\Follower\GetList as FollowerGetList;
use MatDave\ActivityPub\Processors\Follower\Remove;
use MatDave\ActivityPub\Processors\Follower\RemoveMultiple;
use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use PHPUnit\Framework\TestCase;

/**
 * The follower lifecycle over the real processors and the deployed signed
 * delivery: approving (0→1) sends the unchanged Accept; unapproving an
 * approved row (1→0) exactly one signed Undo{Follow} to the remote's current
 * inbox — exact shape with the local owner as actor and the reconstructed
 * Follow embedded, verified signature, the row ends approved = 0; a
 * re-approval after an unapprove a fresh Accept with the deterministic id;
 * deleting a pending row a signed Reject{Follow} and deleting an approved
 * row an Undo{Follow} (single remove and remove-multiple in row order, both
 * rows gone); and the failure matrix — an unfetchable remote (HTTP 500 and a
 * transport exception), a remote without an inbox and a refused POST each
 * warn and never block the local row change.
 *
 * Port of tests/ap_follower_lifecycle_test.php — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 * Byte-exact JSON stays byte-exact: assertSame over the decoded body.
 *
 * The follower manager grid (tests/ap_phase5a_test.php §6) rides along: the
 * real Follower\GetList over the evaluating query fake — the total, the
 * default newest-first order, the actor filter, the approved/pending filter
 * and its combinations, the LIKE search on the remote URI and the columns a
 * row exposes.
 */
final class FollowerLifecycleTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const BOB = 'https://remote.example/bob';
    private const BOB_INBOX = 'https://remote.example/bob/inbox';
    private const CAROL = 'https://remote.example/carol';
    private const CAROL_INBOX = 'https://remote.example/carol/inbox';
    private const ERIN = 'https://remote.example/erin';

    private static function expectedReject(string $followerUri, string $owner): array
    {
        return [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#rejects/followers/' . md5($followerUri),
            'type' => 'Reject',
            'actor' => $owner,
            'object' => ['type' => 'Follow', 'actor' => $followerUri, 'object' => $owner],
            'to' => [$followerUri],
        ];
    }

    private static function followObject(string $followerUri, string $owner): array
    {
        return ['type' => 'Follow', 'actor' => $followerUri, 'object' => $owner];
    }

    /**
     * The manager env with a real signed Delivery over the queued HTTP, a
     * login and the given follower rows.
     *
     * @return array{0: FakeModx, 1: RequestLog, 2: array}
     */
    private static function env(array $responses, array $followers): array
    {
        $keys = Keys::generate();
        $modx = Seeds::modx();
        $actor = Seeds::actor($modx, $keys, 'alice', 1);
        $modx->actors[] = $actor;
        foreach ($followers as $row) {
            $follower = new FakeFollower($row);
            $follower->modx = $modx;
            $modx->followers[] = $follower;
        }
        $log = new RequestLog();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery(new Delivery($modx, Http::client($responses, $log)));
        $modx->services->items['activitypub'] = $svc;
        $modx->user = Seeds::user(1, 'manager');
        return [$modx, $log, $keys];
    }

    private static function bobDoc(array $keys): array
    {
        return Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, $keys['public']);
    }

    private static function carolDoc(array $keys): array
    {
        return Seeds::remoteActorDoc(self::CAROL, self::CAROL_INBOX, $keys['public']);
    }

    private static function bobRow(): array
    {
        return ['id' => 5, 'actor' => 1, 'user' => self::BOB, 'approved' => 0, 'createdon' => 100];
    }

    private static function bobRowApproved(): array
    {
        return ['id' => 5, 'actor' => 1, 'user' => self::BOB, 'approved' => 1, 'createdon' => 100];
    }

    private static function carolRowApproved(): array
    {
        return ['id' => 6, 'actor' => 1, 'user' => self::CAROL, 'approved' => 1, 'createdon' => 200];
    }

    private static function runGrid(FakeModx $modx, array $data): array
    {
        $modx->error->reset();
        return UpdateFromGrid::getInstance($modx, UpdateFromGrid::class, ['data' => json_encode($data)])->run()->response;
    }

    private static function runRemove(FakeModx $modx, array $props): array
    {
        $modx->error->reset();
        $class = ($props['followers'] ?? []) ? RemoveMultiple::class : Remove::class;
        return $class::getInstance($modx, $class, $props)->run()->response;
    }

    private static function warnsContaining(FakeModx $modx, string $needle): int
    {
        return count(array_filter($modx->logs, fn ($log) => $log[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN && str_contains($log[1], $needle)));
    }

    // --- 1. approve 0 -> 1: the Accept is unchanged (base) -----------------

    /** 1 grid approve succeeds */
    public function test_grid_approve_succeeds(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => true])['success']);
    }

    /** 1 row approved 1 */
    public function test_grid_approve_marks_row_approved(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(1, $modx->followers[0]->get('approved'));
    }

    /** 1 exactly one POST */
    public function test_approve_posts_exactly_once(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(1, count($log->posts()));
    }

    /** 1 Accept posted to follower inbox */
    public function test_accept_posted_to_follower_inbox(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(self::BOB_INBOX, (string)$log->posts()[0]->getUri());
    }

    /** 1 Accept exact shape */
    public function test_accept_exact_shape(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(Seeds::expectedAccept(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 1 Accept signature verifies */
    public function test_accept_signature_verifies(): void
    {
        $keys = Keys::generate();
        [$modx, $log, $aliceKeys] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    /** 1 fetch + POST only */
    public function test_approve_fetch_and_post_only(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(2, count($log->all()));
    }

    // --- 2. unapprove 1 -> 0: exactly one signed Undo, row ends approved 0 --

    /** 2 grid unapprove succeeds */
    public function test_grid_unapprove_succeeds(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => false])['success']);
    }

    /** 2 row ends approved 0 */
    public function test_unapprove_row_ends_approved_0(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 2 exactly one POST (the Undo) */
    public function test_unapprove_posts_exactly_once(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(1, count($log->posts()));
    }

    /** 2 Undo posted to the current inbox */
    public function test_undo_posted_to_the_current_inbox(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(self::BOB_INBOX, (string)$log->posts()[0]->getUri());
    }

    /** 2 Undo exact shape */
    public function test_undo_exact_shape(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(Seeds::expectedUndo(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 2 Undo actor is the local owner */
    public function test_undo_actor_is_the_local_owner(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(self::OWNER, json_decode((string)$log->posts()[0]->getBody(), true)['actor']);
    }

    /** 2 embedded Follow actor/object */
    public function test_undo_embedded_follow_actor_object(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(self::followObject(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true)['object']);
    }

    /** 2 Undo signature verifies */
    public function test_undo_signature_verifies(): void
    {
        $keys = Keys::generate();
        [$modx, $log, $aliceKeys] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    /** 2 signed with the local key */
    public function test_undo_signed_with_the_local_key(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(self::OWNER . '#main-key', $log->keyIdOf($log->posts()[0]));
    }

    /** 2 remote fetch is signed (secure mode) */
    public function test_remote_fetch_is_signed(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(self::OWNER . '#main-key', $log->keyIdOf($log->gets()[0]));
    }

    /** 2 fetch + POST only */
    public function test_unapprove_fetch_and_post_only(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(2, count($log->all()));
    }

    // --- 3. unapprove then re-approve: Undo, then a fresh Accept -----------

    /** 3 re-approve succeeds */
    public function test_reapprove_succeeds(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => true])['success']);
    }

    /** 3 row approved 1 */
    public function test_reapprove_row_approved_1(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(1, $modx->followers[0]->get('approved'));
    }

    /** 3 two POSTs (Undo, Accept) */
    public function test_reapprove_two_posts(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(2, count($log->posts()));
    }

    /** 3 first is the Undo */
    public function test_reapprove_first_is_the_undo(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame('Undo', json_decode((string)$log->posts()[0]->getBody(), true)['type']);
    }

    /** 3 second is a fresh Accept */
    public function test_reapprove_second_is_a_fresh_accept(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(Seeds::expectedAccept(self::BOB, self::OWNER), json_decode((string)$log->posts()[1]->getBody(), true));
    }

    /** 3 the Accept id is the deterministic one */
    public function test_reapprove_accept_id_is_deterministic(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
            Http::jsonResponse(self::bobDoc($keys)), new Response(202),
        ], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::runGrid($modx, ['id' => 5, 'approved' => true]);
        self::assertSame(Seeds::expectedAccept(self::BOB, self::OWNER)['id'], json_decode((string)$log->posts()[1]->getBody(), true)['id']);
    }

    // --- 4. delete of a pending row: Reject delivered ----------------------

    /** 4 remove succeeds */
    public function test_pending_remove_succeeds(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::assertTrue(self::runRemove($modx, ['id' => 5])['success']);
    }

    /** 4 the pending row is gone */
    public function test_pending_remove_row_gone(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(0, count($modx->followers));
    }

    /** 4 the removal is logged as a manager action */
    public function test_pending_remove_logged_as_manager_action(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame('activitypub.follower_delete', $modx->managerLogs[0]->get('action'));
    }

    /** 4 exactly one POST (the Reject) */
    public function test_pending_remove_posts_exactly_once(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(1, count($log->posts()));
    }

    /** 4 Reject posted to the follower inbox */
    public function test_reject_posted_to_the_follower_inbox(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(self::BOB_INBOX, (string)$log->posts()[0]->getUri());
    }

    /** 4 Reject exact shape */
    public function test_reject_exact_shape(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(self::expectedReject(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    /** 4 Reject signature verifies */
    public function test_reject_signature_verifies(): void
    {
        $keys = Keys::generate();
        [$modx, $log, $aliceKeys] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertTrue(Signature::verifies($log->posts()[0], $aliceKeys['public']));
    }

    // --- 5. delete of an approved row: Undo delivered ----------------------

    /** 5 remove succeeds */
    public function test_approved_remove_succeeds(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::assertTrue(self::runRemove($modx, ['id' => 5])['success']);
    }

    /** 5 the approved row is gone */
    public function test_approved_remove_row_gone(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(0, count($modx->followers));
    }

    /** 5 exactly one POST (the Undo) */
    public function test_approved_remove_posts_exactly_once(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(1, count($log->posts()));
    }

    /** 5 Undo exact shape */
    public function test_approved_remove_undo_exact_shape(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(202)], [self::bobRowApproved()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(Seeds::expectedUndo(self::BOB, self::OWNER), json_decode((string)$log->posts()[0]->getBody(), true));
    }

    // --- 6. remove multiple: pending then approved in row order ------------

    /** 6 remove multiple succeeds */
    public function test_remove_multiple_succeeds(): void
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::carolDoc($carolKeys)), new Response(202),
        ], [self::bobRow(), self::carolRowApproved()]);
        self::assertTrue(self::runRemove($modx, ['followers' => '5,6'])['success']);
    }

    /** 6 both rows are gone */
    public function test_remove_multiple_rows_gone(): void
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::carolDoc($carolKeys)), new Response(202),
        ], [self::bobRow(), self::carolRowApproved()]);
        self::runRemove($modx, ['followers' => '5,6']);
        self::assertSame(0, count($modx->followers));
    }

    /** 6 two POSTs (Reject, Undo) */
    public function test_remove_multiple_two_posts(): void
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::carolDoc($carolKeys)), new Response(202),
        ], [self::bobRow(), self::carolRowApproved()]);
        self::runRemove($modx, ['followers' => '5,6']);
        self::assertSame(2, count($log->posts()));
    }

    /** 6 first is the Reject to bob */
    public function test_remove_multiple_first_is_the_reject_to_bob(): void
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::carolDoc($carolKeys)), new Response(202),
        ], [self::bobRow(), self::carolRowApproved()]);
        self::runRemove($modx, ['followers' => '5,6']);
        self::assertSame(['Reject', self::BOB_INBOX], [
            json_decode((string)$log->posts()[0]->getBody(), true)['type'],
            (string)$log->posts()[0]->getUri(),
        ]);
    }

    /** 6 second is the Undo to carol */
    public function test_remove_multiple_second_is_the_undo_to_carol(): void
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $log] = self::env([
            Http::jsonResponse(self::bobDoc($bobKeys)), new Response(202),
            Http::jsonResponse(self::carolDoc($carolKeys)), new Response(202),
        ], [self::bobRow(), self::carolRowApproved()]);
        self::runRemove($modx, ['followers' => '5,6']);
        self::assertSame(['Undo', self::CAROL_INBOX], [
            json_decode((string)$log->posts()[1]->getBody(), true)['type'],
            (string)$log->posts()[1]->getUri(),
        ]);
    }

    // --- 7a. HTTP 500 on the actor fetch during unapprove ------------------

    /** 7a unapprove succeeds without a remote actor */
    public function test_unapprove_succeeds_with_http_500_fetch(): void
    {
        [$modx] = self::env([new Response(500)], [self::bobRowApproved()]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => false])['success']);
    }

    /** 7a the row still ends approved 0 */
    public function test_unapprove_http_500_row_still_ends_approved_0(): void
    {
        [$modx] = self::env([new Response(500)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 7a the fetch failure warned */
    public function test_unapprove_http_500_fetch_warned(): void
    {
        [$modx] = self::env([new Response(500)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(1, self::warnsContaining($modx, 'could not be fetched'));
    }

    /** 7a nothing posted */
    public function test_unapprove_http_500_nothing_posted(): void
    {
        [$modx, $log] = self::env([new Response(500)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, count($log->posts()));
    }

    // --- 7b. transport failure on the actor fetch during a pending delete --

    /** 7b remove succeeds without a remote actor */
    public function test_pending_remove_succeeds_on_transport_failure(): void
    {
        [$modx] = self::env([new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::BOB))], [self::bobRow()]);
        self::assertTrue(self::runRemove($modx, ['id' => 5])['success']);
    }

    /** 7b the pending row is still gone */
    public function test_pending_remove_row_still_gone_on_transport_failure(): void
    {
        [$modx] = self::env([new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::BOB))], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(0, count($modx->followers));
    }

    /** 7b the transport failure warned */
    public function test_pending_remove_transport_failure_warned(): void
    {
        [$modx] = self::env([new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::BOB))], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(1, self::warnsContaining($modx, 'unable to fetch remote actor'));
    }

    /** 7b the unfetchable remote warned */
    public function test_pending_remove_unfetchable_remote_warned(): void
    {
        [$modx] = self::env([new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::BOB))], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(1, self::warnsContaining($modx, 'could not be fetched'));
    }

    /** 7b nothing posted */
    public function test_pending_remove_nothing_posted_on_transport_failure(): void
    {
        [$modx, $log] = self::env([new ConnectException('cURL error 6: could not resolve host', new Request('GET', self::BOB))], [self::bobRow()]);
        self::runRemove($modx, ['id' => 5]);
        self::assertSame(0, count($log->posts()));
    }

    // --- 7c. a remote without an inbox: warn, unapprove still completes ----

    /** 7c unapprove succeeds without an inbox */
    public function test_unapprove_succeeds_without_an_inbox(): void
    {
        [$modx] = self::env([Http::jsonResponse(['id' => self::BOB, 'type' => 'Person'])], [self::bobRowApproved()]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => false])['success']);
    }

    /** 7c the row still ends approved 0 */
    public function test_unapprove_without_inbox_row_still_ends_approved_0(): void
    {
        [$modx] = self::env([Http::jsonResponse(['id' => self::BOB, 'type' => 'Person'])], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 7c the missing inbox warned */
    public function test_unapprove_without_inbox_warned(): void
    {
        [$modx] = self::env([Http::jsonResponse(['id' => self::BOB, 'type' => 'Person'])], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(1, self::warnsContaining($modx, 'exposes no inbox'));
    }

    /** 7c nothing posted */
    public function test_unapprove_without_inbox_nothing_posted(): void
    {
        [$modx, $log] = self::env([Http::jsonResponse(['id' => self::BOB, 'type' => 'Person'])], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, count($log->posts()));
    }

    // --- 7d. a failed POST is logged, the unapprove still completes --------

    /** 7d unapprove succeeds against a refused Undo */
    public function test_unapprove_succeeds_against_a_refused_undo(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(403)], [self::bobRowApproved()]);
        self::assertTrue(self::runGrid($modx, ['id' => 5, 'approved' => false])['success']);
    }

    /** 7d the row still ends approved 0 */
    public function test_unapprove_refused_row_still_ends_approved_0(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(403)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(0, $modx->followers[0]->get('approved'));
    }

    /** 7d the refusal warned */
    public function test_unapprove_refused_warned(): void
    {
        $keys = Keys::generate();
        [$modx] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(403)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(1, self::warnsContaining($modx, 'was not accepted by'));
    }

    /** 7d the Undo was attempted */
    public function test_unapprove_refused_undo_was_attempted(): void
    {
        $keys = Keys::generate();
        [$modx, $log] = self::env([Http::jsonResponse(self::bobDoc($keys)), new Response(403)], [self::bobRowApproved()]);
        self::runGrid($modx, ['id' => 5, 'approved' => false]);
        self::assertSame(1, count($log->posts()));
    }

    // --- 8. the follower grid (ap_phase5a §6) ------------------------------

    /**
     * The manager grid env of section 6: the evaluating modX, a login and
     * bob (pending, actor 1), carol (approved, actor 1) and erin (approved,
     * actor 2), oldest to newest.
     */
    private static function gridEnv(): ConditionModx
    {
        $modx = new ConditionModx();
        $modx->user = Seeds::user(1, 'manager');
        foreach ([
            self::bobRow(),
            ['id' => 6, 'actor' => 1, 'user' => self::CAROL, 'approved' => 1, 'createdon' => 200],
            ['id' => 7, 'actor' => 2, 'user' => self::ERIN, 'approved' => 1, 'createdon' => 300],
        ] as $row) {
            $follower = new FakeFollower($row);
            $follower->modx = $modx;
            $modx->followers[] = $follower;
        }
        return $modx;
    }

    private static function runList(ConditionModx $modx, array $props = []): array
    {
        $modx->error->reset();
        $response = FollowerGetList::getInstance($modx, FollowerGetList::class, $props)->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    /** 6a all followers */
    public function test_follower_grid_total(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10]);
        self::assertSame(3, $body['total']);
    }

    /** 6b newest first */
    public function test_follower_grid_is_newest_first(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10]);
        self::assertSame(self::ERIN, $body['results'][0]['user']);
    }

    /** 6c actor filter */
    public function test_follower_grid_actor_filter(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'actor' => 1]);
        self::assertSame(2, $body['total']);
    }

    /** 6d actor filter sorts by createdon desc */
    public function test_follower_grid_actor_filter_is_newest_first(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'actor' => 1]);
        self::assertSame([self::CAROL, self::BOB], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6e search on the remote uri */
    public function test_follower_grid_search_on_the_remote_uri(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'query' => 'carol']);
        self::assertSame([self::CAROL], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6f search is case insensitive */
    public function test_follower_grid_search_is_case_insensitive(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'query' => 'REMOTE']);
        self::assertSame(3, $body['total']);
    }

    /**
     * 6g follower list carries no secrets — the old check could only ever
     * pass (the Follower model has no secret column and the grid joins
     * nothing), so the intent is pinned as the exact row shape instead.
     */
    public function test_follower_grid_rows_carry_only_the_grid_columns(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10]);
        self::assertSame(['id', 'actor', 'user', 'approved', 'createdon'], array_keys($body['results'][0]));
        self::assertSame(
            ['id' => 5, 'actor' => 1, 'user' => self::BOB, 'approved' => 0, 'createdon' => 100],
            $body['results'][2]
        );
        foreach ($body['results'] as $row) {
            foreach (['privatekey', 'user_password', 'user_cachepwd', 'user_remote_key', 'user_remote_data'] as $sensitive) {
                self::assertArrayNotHasKey($sensitive, $row);
            }
        }
    }

    /** 6h the anonymous grid is denied (added: §6 had no login-gate check) */
    public function test_follower_grid_without_a_login_is_denied(): void
    {
        $modx = self::gridEnv();
        $modx->user = null;
        self::assertFalse(self::runList($modx, ['start' => 0, 'limit' => 10])['success']);
    }

    /** 6i approved filter keeps approved rows only */
    public function test_follower_grid_approved_filter(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'approved' => '1']);
        self::assertSame(2, $body['total']);
        self::assertSame([self::ERIN, self::CAROL], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6j approved filter value 0 keeps pending rows only */
    public function test_follower_grid_pending_filter(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'approved' => '0']);
        self::assertSame(1, $body['total']);
        self::assertSame([self::BOB], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6k approved filter combines with the actor filter */
    public function test_follower_grid_approved_filter_combines_with_actor(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'approved' => '1', 'actor' => 1]);
        self::assertSame(1, $body['total']);
        self::assertSame([self::CAROL], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6l approved filter combines with the search */
    public function test_follower_grid_approved_filter_combines_with_search(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'approved' => '1', 'query' => 'carol']);
        self::assertSame([self::CAROL], array_map(fn ($r) => $r['user'], $body['results']));
    }

    /** 6m an unknown approved value filters nothing */
    public function test_follower_grid_invalid_approved_filter_is_ignored(): void
    {
        $body = self::runList(self::gridEnv(), ['start' => 0, 'limit' => 10, 'approved' => 'pending']);
        self::assertSame(3, $body['total']);
    }

    /** 6n the login gate still applies with an approved filter */
    public function test_follower_grid_approved_filter_without_a_login_is_denied(): void
    {
        $modx = self::gridEnv();
        $modx->user = null;
        self::assertFalse(self::runList($modx, ['start' => 0, 'limit' => 10, 'approved' => '0'])['success']);
    }
}
