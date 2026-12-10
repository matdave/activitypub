<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Blocklist;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The activitypub.blocklist enforcement: parsing and matching of the
 * setting, the 403 at the inbox before any HTTP, and the delivery skipping
 * blocked recipients (and all-blocked batches) without breaking an
 * unblocked delivery.
 *
 * Port of the blocklist sections of tests/ap_phase6b_test.php (1, 11, 12) —
 * one test method per old check(), the old label (1.1, 11.1, ...) named in
 * a comment on the matching assertion. Byte-exact JSON stays byte-exact.
 */
final class BlocklistTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const POST7 = 'https://social.mysite.tld/activitypub/users/alice/posts/7';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const BOB_URI = 'https://remote.example/users/bob';
    private const TRUDY_URI = 'https://evil.test/users/trudy';
    private const EVIL_BLOCKLIST = "evil.test\nspam.example";

    // --- 1. blocklist: parsing and matching ---------------------------------

    private static function blocklistEnv(): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        return [$modx, new Blocklist($modx)];
    }

    /** 1.1 */
    public function test_exact_host_matches(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://evil.test/users/bob'));
    }

    /** 1.2 */
    public function test_subdomain_matches(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://sub.evil.test/users/bob'));
    }

    /** 1.3 */
    public function test_deep_subdomain_matches(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://a.b.evil.test/x'));
    }

    /** 1.4 */
    public function test_notevil_test_does_not_match(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertFalse($blocklist->isBlocked('https://notevil.test/users/bob'));
    }

    /** 1.5 */
    public function test_eviltests_test_does_not_match(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertFalse($blocklist->isBlocked('https://eviltests.test/users/bob'));
    }

    /** 1.6 */
    public function test_second_entry_matches(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://spam.example/inbox'));
    }

    /** 1.7 */
    public function test_entry_with_scheme_and_path_matches(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://blockme.test/inbox'));
    }

    /** 1.8 */
    public function test_unlisted_host_passes(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertFalse($blocklist->isBlocked('https://remote.example/users/bob'));
    }

    /** 1.9 */
    public function test_a_uri_without_a_host_is_never_blocked(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertFalse($blocklist->isBlocked('/activitypub/users/alice'));
    }

    /** 1.10 */
    public function test_port_is_ignored(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
        self::assertTrue($blocklist->isBlocked('https://evil.test:8443/inbox'));
    }

    /** 1.11 */
    public function test_at_host_entry(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = '@evil.test, @mara@handle.test, EVIL2.TEST';
        self::assertTrue($blocklist->isBlocked('https://evil.test/users/bob'));
    }

    /** 1.12 */
    public function test_at_user_at_host_entry(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = '@evil.test, @mara@handle.test, EVIL2.TEST';
        self::assertTrue($blocklist->isBlocked('https://mara.handle.test/users/mara'));
    }

    /** 1.13 */
    public function test_case_insensitive_entry_and_host(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = '@evil.test, @mara@handle.test, EVIL2.TEST';
        self::assertTrue($blocklist->isBlocked('https://Sub.Evil2.Test/x'));
    }

    /** 1.14 */
    public function test_an_at_user_at_host_entry_blocks_the_whole_host(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = '@evil.test, @mara@handle.test, EVIL2.TEST';
        self::assertTrue($blocklist->isBlocked('https://handle.test/users/other'));
    }

    /** 1.15 */
    public function test_empty_setting_blocks_nothing(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = '';
        self::assertFalse($blocklist->isBlocked('https://evil.test/users/bob'));
    }

    /** 1.16 — the setting is re-read on every call: a changed value takes effect at once */
    public function test_setting_change_picked_up_blocked(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = 'first.test';
        self::assertTrue($blocklist->isBlocked('https://first.test/x'));
    }

    /** 1.17 */
    public function test_setting_change_picked_up_old_host_free(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = 'first.test';
        $blocklist->isBlocked('https://first.test/x');
        $modx->config[Blocklist::SETTING] = 'second.test';
        self::assertFalse($blocklist->isBlocked('https://first.test/x'));
    }

    /** 1.18 */
    public function test_setting_change_picked_up_new_host_blocked(): void
    {
        [$modx, $blocklist] = self::blocklistEnv();
        $modx->config[Blocklist::SETTING] = 'first.test';
        $blocklist->isBlocked('https://first.test/x');
        $modx->config[Blocklist::SETTING] = 'second.test';
        self::assertTrue($blocklist->isBlocked('https://second.test/x'));
    }

    /** 1.19 */
    public function test_parse_drops_junk(): void
    {
        self::assertSame(
            ['evil.test', 'ok.test', 'trailing.test'],
            Blocklist::parse("evil.test,,  \nnot a host!@, *.wild.test, ok.test/path, trailing.test."),
        );
    }

    // --- 11. inbox: blocked hosts are refused before any http ------------------

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog} the inbox env with the evil blocklist */
    private static function inboxEnv(array $responses = [], string $blocklist = self::EVIL_BLOCKLIST): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        if ($blocklist !== '') {
            $modx->config[Blocklist::SETTING] = $blocklist;
        }
        $modx->cacheManager = new FakeCacheManager();
        $keys = Keys::generate();
        $actor = new MagicActor(['id' => 1, 'username' => 'alice', 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        $modx->resources[42] = new FakeResource(['id' => 42, 'pagetitle' => 'P42', 'published' => 1, 'deleted' => 0]);
        $inbox = new Inbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), Http::client($responses, $log), new HttpFactory());
        return [$modx, $inbox, $log];
    }

    private static function trudyLike(string $id): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::TRUDY_URI . '#likes/' . $id,
            'type' => 'Like',
            'actor' => self::TRUDY_URI,
            'object' => self::POST7,
        ];
    }

    private static function plainInboxRequest(array $activity): \GuzzleHttp\Psr7\ServerRequest
    {
        $request = new \GuzzleHttp\Psr7\ServerRequest('POST', self::INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode($activity));
        return $request->withParsedBody($activity)->withAttribute('alias', 'alice');
    }

    /** 11.1 — the unsigned blocked request is a 403 */
    public function test_unsigned_blocked_request_is_403(): void
    {
        [, $inbox] = self::inboxEnv();
        $resp = $inbox->post(self::plainInboxRequest(self::trudyLike('1')));
        self::assertSame(403, $resp->getStatusCode());
    }

    /** 11.2 */
    public function test_unsigned_blocked_body_names_the_block(): void
    {
        [, $inbox] = self::inboxEnv();
        $body = json_decode((string)$inbox->post(self::plainInboxRequest(self::trudyLike('1')))->getBody(), true);
        self::assertSame([false, 'Blocked'], [$body['success'] ?? null, $body['error'] ?? null]);
    }

    /** 11.3 */
    public function test_unsigned_blocked_zero_http(): void
    {
        [$modx, $inbox, $log] = self::inboxEnv();
        $inbox->post(self::plainInboxRequest(self::trudyLike('1')));
        self::assertSame(0, count($log->all()));
    }

    /** 11.4 */
    public function test_unsigned_blocked_warn_logged(): void
    {
        [$modx, $inbox] = self::inboxEnv();
        $inbox->post(self::plainInboxRequest(self::trudyLike('1')));
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'blocked actor'));
    }

    /** 11.5 — even a perfectly signed activity from a blocked host never reaches the key fetch */
    public function test_signed_blocked_request_is_403(): void
    {
        [, $inbox] = self::inboxEnv();
        $trudyKeys = Keys::generate();
        $resp = $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::trudyLike('2'), self::TRUDY_URI . '#main-key', $trudyKeys['private']));
        self::assertSame(403, $resp->getStatusCode());
    }

    /** 11.6 */
    public function test_signed_blocked_body_names_the_block(): void
    {
        [, $inbox] = self::inboxEnv();
        $trudyKeys = Keys::generate();
        $body = json_decode((string)$inbox->post(Signature::inboxRequest(self::INBOX_URL, self::trudyLike('2'), self::TRUDY_URI . '#main-key', $trudyKeys['private']))->getBody(), true);
        self::assertSame([false, 'Blocked'], [$body['success'] ?? null, $body['error'] ?? null]);
    }

    /** 11.7 */
    public function test_signed_blocked_zero_http(): void
    {
        [, $inbox, $log] = self::inboxEnv();
        $trudyKeys = Keys::generate();
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::trudyLike('2'), self::TRUDY_URI . '#main-key', $trudyKeys['private']));
        self::assertSame(0, count($log->all()));
    }

    /** 11.8 — the rest of the status matrix is untouched */
    public function test_without_blocklist_unsigned_is_401(): void
    {
        [, $inbox] = self::inboxEnv([], '');
        $resp = $inbox->post(self::plainInboxRequest(['type' => 'Like', 'actor' => self::TRUDY_URI, 'object' => self::POST7]));
        self::assertSame(401, $resp->getStatusCode());
    }

    /** 11.9 */
    public function test_an_allowed_actor_is_still_accepted(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::inboxEnv([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB_URI, self::BOB_URI . '/inbox', $bobKeys['public']))], '');
        $like = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB_URI . '#likes/1', 'type' => 'Like', 'actor' => self::BOB_URI, 'object' => self::POST7];
        $resp = $inbox->post(Signature::inboxRequest(self::INBOX_URL, $like, self::BOB_URI . '#main-key', $bobKeys['private']));
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 11.10 */
    public function test_the_allowed_like_is_stored(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::inboxEnv([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB_URI, self::BOB_URI . '/inbox', $bobKeys['public']))], '');
        $like = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB_URI . '#likes/1', 'type' => 'Like', 'actor' => self::BOB_URI, 'object' => self::POST7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $like, self::BOB_URI . '#main-key', $bobKeys['private']));
        self::assertSame(1, count($modx->inbounds));
    }

    /** 11.11 */
    public function test_an_empty_blocklist_never_blocks(): void
    {
        [, $inbox] = self::inboxEnv([], '');
        $trudyKeys = Keys::generate();
        $resp = $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::trudyLike('3'), self::TRUDY_URI . '#main-key', $trudyKeys['private']));
        self::assertSame(401, $resp->getStatusCode());
    }

    /** 11.12 */
    public function test_the_flow_proceeds_to_the_key_fetch(): void
    {
        [, $inbox, $log] = self::inboxEnv([], '');
        $trudyKeys = Keys::generate();
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::trudyLike('3'), self::TRUDY_URI . '#main-key', $trudyKeys['private']));
        self::assertSame(self::TRUDY_URI, (string)$log->all()[0]->getUri());
    }

    // --- 12. delivery: blocked recipients are skipped ---------------------------

    /** @return array{0: QueryApplyingModx, 1: MagicActor, 2: Delivery, 3: RequestLog} the delivery env with the blocklist */
    private static function deliveryEnv(array $responses = [], string $blocklist = self::EVIL_BLOCKLIST): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        if ($blocklist !== '') {
            $modx->config[Blocklist::SETTING] = $blocklist;
        }
        $modx->cacheManager = new FakeCacheManager();
        $keys = Keys::generate();
        $actor = new MagicActor(['id' => 1, 'username' => 'alice', 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        $modx->resources[42] = new FakeResource(['id' => 42, 'pagetitle' => 'P42', 'published' => 1, 'deleted' => 0]);
        $delivery = new Delivery($modx, Http::client($responses, $log));
        return [$modx, $actor, $delivery, $log];
    }

    private static function addFollowerRow(QueryApplyingModx $modx, int $actorId, string $user): void
    {
        $row = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower(['actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
    }

    /** 12.1 */
    public function test_only_the_allowed_inbox_is_posted_to(): void
    {
        [, , $results] = $this->mixedFollowersDelivery();
        self::assertSame([self::BOB_URI . '/inbox'], array_keys($results));
    }

    /** 12.2 */
    public function test_the_post_succeeded(): void
    {
        [, , $results] = $this->mixedFollowersDelivery();
        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $results[self::BOB_URI . '/inbox']);
    }

    /** 12.3 */
    public function test_no_request_reached_the_blocked_host(): void
    {
        [, $log] = $this->mixedFollowersDelivery();
        self::assertSame(0, count(array_filter($log->all(), fn($r) => str_contains((string)$r->getUri(), 'evil.test'))));
    }

    /** 12.4 */
    public function test_the_skip_is_info_logged(): void
    {
        [$modx] = $this->mixedFollowersDelivery();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'skipping ' . self::TRUDY_URI));
    }

    /** 12.5 */
    public function test_the_skipped_count_is_reported(): void
    {
        [$modx] = $this->mixedFollowersDelivery();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, '1 blocked recipient(s) skipped'));
    }

    /** @return array{0: QueryApplyingModx, 1: RequestLog, 2: array} the delivery over an allowed and a blocked follower */
    private function mixedFollowersDelivery(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB_URI, self::BOB_URI . '/inbox', $bobKeys['public'])),
            new \GuzzleHttp\Psr7\Response(202),
        ]);
        self::addFollowerRow($modx, 1, self::BOB_URI);
        self::addFollowerRow($modx, 1, self::TRUDY_URI);
        $results = $delivery->deliver($modx->activities[0], $actor);
        return [$modx, $log, $results];
    }

    /** 12.6 — a batch of only blocked followers: nothing is fetched, nothing is posted */
    public function test_an_all_blocked_batch_has_no_results(): void
    {
        [$modx, , , , $results] = $this->allBlockedDelivery();
        self::assertSame([], $results);
    }

    /** 12.7 */
    public function test_an_all_blocked_batch_sends_nothing(): void
    {
        [, , $log] = $this->allBlockedDelivery();
        self::assertSame(0, count($log->all()));
    }

    /** @return array{0: QueryApplyingModx, 1: Delivery, 2: RequestLog, 3: MagicActor, 4: array} the delivery over only blocked followers */
    private function allBlockedDelivery(): array
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv();
        self::addFollowerRow($modx, 1, self::TRUDY_URI);
        self::addFollowerRow($modx, 1, 'https://spam.example/users/sven');
        $results = $delivery->deliver($modx->activities[0], $actor);
        return [$modx, $delivery, $log, $actor, $results];
    }

    /** 12.8 — a directly addressed blocked recipient */
    public function test_a_blocked_direct_recipient_is_skipped(): void
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv();
        $results = $delivery->deliver($modx->activities[0], $actor, null, ['https://evil.test/carol']);
        self::assertSame([], $results);
    }

    /** 12.9 */
    public function test_no_http_for_the_blocked_direct_recipient(): void
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv();
        $delivery->deliver($modx->activities[0], $actor, null, ['https://evil.test/carol']);
        self::assertSame(0, count($log->all()));
    }

    /** 12.10 — a shared inbox on a blocked host falls through to the personal inbox */
    public function test_the_personal_inbox_is_used(): void
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(['id' => self::BOB_URI, 'type' => 'Person', 'inbox' => self::BOB_URI . '/inbox', 'endpoints' => ['sharedInbox' => 'https://evil.test/shared']]),
            new \GuzzleHttp\Psr7\Response(202),
        ]);
        self::addFollowerRow($modx, 1, self::BOB_URI);
        $results = $delivery->deliver($modx->activities[0], $actor);
        self::assertSame([self::BOB_URI . '/inbox'], array_keys($results));
    }

    /** 12.11 — every inbox candidate on a blocked host: no post at all */
    public function test_all_candidates_blocked_no_post(): void
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(['id' => self::BOB_URI, 'type' => 'Person', 'inbox' => 'https://evil.test/bob/inbox', 'endpoints' => ['sharedInbox' => 'https://evil.test/shared']]),
        ]);
        self::addFollowerRow($modx, 1, self::BOB_URI);
        $results = $delivery->deliver($modx->activities[0], $actor);
        self::assertSame([], $results);
    }

    /** 12.12 */
    public function test_all_candidates_blocked_nothing_was_sent(): void
    {
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(['id' => self::BOB_URI, 'type' => 'Person', 'inbox' => 'https://evil.test/bob/inbox', 'endpoints' => ['sharedInbox' => 'https://evil.test/shared']]),
        ]);
        self::addFollowerRow($modx, 1, self::BOB_URI);
        $delivery->deliver($modx->activities[0], $actor);
        self::assertSame(0, count($log->posts()));
    }

    /** 12.13 — the blocklist never breaks an unblocked delivery */
    public function test_unblocked_delivery_unchanged(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB_URI, self::BOB_URI . '/inbox', $bobKeys['public'])),
            new \GuzzleHttp\Psr7\Response(202),
        ], '');
        self::addFollowerRow($modx, 1, self::BOB_URI);
        $results = $delivery->deliver($modx->activities[0], $actor);
        self::assertSame([self::BOB_URI . '/inbox' => ['ok' => true, 'status' => 202, 'error' => null]], $results);
    }

    /** 12.14 */
    public function test_no_blocklist_logging_without_blocks(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $actor, $delivery, $log] = self::deliveryEnv([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB_URI, self::BOB_URI . '/inbox', $bobKeys['public'])),
            new \GuzzleHttp\Psr7\Response(202),
        ], '');
        self::addFollowerRow($modx, 1, self::BOB_URI);
        $delivery->deliver($modx->activities[0], $actor);
        self::assertSame(0, count(array_filter(
            array_map(fn($l) => $l[1], $modx->logsAt(modX::LOG_LEVEL_INFO)),
            fn($m) => str_contains($m, 'blocklist'),
        )));
    }
}
