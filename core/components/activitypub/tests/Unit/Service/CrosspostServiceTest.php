<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCredential;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\MemoryCrosspostStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use MatDave\ActivityPub\Utils\MastodonClient;
use MatDave\ActivityPub\Utils\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * The publish hook and the worker path of cross-posting: gating by the
 * credential, content composition, the create/update/delete reuse of the
 * stored Mastodon id, the classified failure states, the token-invalid
 * credential flag and the summary counters of the drain.
 *
 * No real Mastodon instance is contacted; the client runs against the
 * recorded Guzzle handler and the DNS resolver is stubbed.
 */
final class CrosspostServiceTest extends TestCase
{
    private const TOKEN = 'super-secret-token';
    private const HOST = 'mastodon.social';

    private FakeModxBox $box;

    private SeamDelivery $seam;

    protected function setUp(): void
    {
        $this->box = new FakeModxBox();
    }

    /** @return array{0: Service, 1: MemoryCrosspostStore, 2: RequestLog, 3: FakeModxBox} */
    private function env(array $responses): array
    {
        $log = new RequestLog();
        $modx = $this->box->modx;
        $store = new MemoryCrosspostStore();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $this->seam = new SeamDelivery($modx);
        $svc->setDelivery($this->seam);
        $svc->setCrosspostQueue(new CrosspostQueue($modx, $store));
        $svc->setMastodonClient(new MastodonClient(
            $modx,
            Http::client($responses, $log),
            static fn (): array => ['93.184.216.34']
        ));
        $svc->setSecretBox(new SecretBox($modx));

        return [$svc, $store, $log, $this->box];
    }

    private static function statusResponse(string $id = '9001'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => $id,
            'url' => 'https://mastodon.social/@alice/' . $id,
        ]));
    }

    private static function activity(string $action, int $resource = 0, int $status = 0): FakeActivity
    {
        return new FakeActivity([
            'id' => 10,
            'actor' => 1,
            'action' => $action,
            'resource' => $resource,
            'status' => $status > 0 ? $status : null,
        ]);
    }

    public function test_a_resource_create_is_posted_and_the_remote_id_is_stored(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $resource = $box->resource(42, 'Hello world', 'public');

        $result = $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame([], $result);
        self::assertCount(1, $store->rows);
        $row = $store->rows[1];
        self::assertSame('sent', $row['state']);
        self::assertSame('9001', $row['remoteid']);
        self::assertSame('https://mastodon.social/@alice/9001', $row['remoteurl']);

        self::assertCount(1, $log->requests);
        parse_str((string)$log->requests[0]->getBody(), $form);
        self::assertSame("Hello world\n\n" . $resource, $form['status']);
        self::assertSame('public', $form['visibility']);
    }

    public function test_a_pending_activity_is_not_crossposted(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->credential(self::TOKEN);
        $box->resource(42, 'Pending', 'public');
        $activity = self::activity('Create', 42);
        $activity->set('approved', 0);

        $svc->publishActivity($activity, $box->actor());

        self::assertSame([], $store->rows);
        self::assertSame([], $log->all());
    }

    public function test_an_approved_activity_without_a_snapshot_is_not_crossposted(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->credential(self::TOKEN);
        $box->resource(42, 'Unreviewed edit', 'public');
        $activity = self::activity('Create', 42);
        $activity->set('approved', 1);

        $svc->publishActivity($activity, $box->actor());

        self::assertSame([], $store->rows);
        self::assertSame([], $log->all());
    }

    public function test_a_status_create_posts_its_text_and_maps_the_audience_to_private(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->status(7, 'A status', 'followers');

        $svc->publishActivity(self::activity('Create', 0, 7), $box->actor());

        $row = $store->rows[1];
        self::assertSame('status', $row['kind']);
        self::assertSame(7, $row['target']);
        parse_str((string)$log->requests[0]->getBody(), $form);
        self::assertSame('A status', $form['status']);
        self::assertSame('private', $form['visibility']);
    }

    public function test_an_unlisted_resource_posts_as_unlisted(): void
    {
        [$svc, , $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'unlisted');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        parse_str((string)$log->requests[0]->getBody(), $form);
        self::assertSame('unlisted', $form['visibility']);
    }

    public function test_the_backfill_path_never_cross_posts(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Historical', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor(), false);

        self::assertSame([], $store->rows);
        self::assertSame([], $log->requests);
    }

    public function test_no_credential_means_no_row_and_no_http(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame([], $store->rows);
        self::assertSame([], $log->requests);
    }

    public function test_enabled_false_means_no_row_and_no_http(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN, ['enabled' => false]);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame([], $store->rows);
        self::assertSame([], $log->requests);
    }

    public function test_an_undecryptable_secret_goes_dead_without_a_crash(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->credentialRow()->set('secret', 'v1:garbage');
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertCount(1, $store->rows);
        self::assertSame('dead', $store->rows[1]['state']);
        self::assertSame(CrosspostQueue::REASON_SECRET_UNREADABLE, $store->rows[1]['lasterror']);
        self::assertSame([], $log->requests);
        self::assertStringNotContainsString(self::TOKEN, implode("\n", $box->modx->messages()));
    }

    public function test_an_update_edits_the_stored_remote_id(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse(), self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());
        $box->modx->resources[42]->set('pagetitle', 'Hello again');
        $svc->publishActivity(self::activity('Update', 42), $box->actor());

        self::assertCount(1, $store->rows);
        self::assertCount(2, $log->requests);
        self::assertSame('PUT', $log->requests[1]->getMethod());
        self::assertSame('https://mastodon.social/api/v1/statuses/9001', (string)$log->requests[1]->getUri());
        parse_str((string)$log->requests[1]->getBody(), $form);
        self::assertStringStartsWith('Hello again', $form['status']);
        self::assertSame('9001', $store->rows[1]['remoteid']);
    }

    public function test_a_delete_removes_the_remote_status_and_settles_the_row(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse(), new Response(200, [], json_encode(['id' => '9001']))]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());
        $svc->publishActivity(self::activity('Delete', 42), $box->actor());

        self::assertCount(2, $log->requests);
        self::assertSame('DELETE', $log->requests[1]->getMethod());
        self::assertSame('sent', $store->rows[1]['state']);
        self::assertSame('', $store->rows[1]['remoteid']);
        self::assertSame(CrosspostQueue::REASON_DELETED, $store->rows[1]['lasterror']);
    }

    public function test_a_401_invalidates_the_credential_and_dead_letters_the_row(): void
    {
        [$svc, $store, $log, $box] = $this->env([new Response(401), self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame('dead', $store->rows[1]['state']);
        self::assertSame(CrosspostQueue::REASON_TOKEN_INVALID, $store->rows[1]['lasterror']);
        $meta = json_decode((string)$box->credentialRow()->get('meta'), true);
        self::assertTrue($meta['invalid']);
        self::assertSame('token_invalid', $meta['invalid_reason']);

        // a later publish performs no enqueue and no HTTP
        $box->status(8, 'Another', 'public');
        $svc->publishActivity(self::activity('Create', 0, 8), $box->actor());
        self::assertCount(1, $store->rows);
        self::assertCount(1, $log->requests);
    }

    public function test_a_422_turns_the_row_dead_immediately(): void
    {
        [$svc, $store, , $box] = $this->env([new Response(422)]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame('dead', $store->rows[1]['state']);
        self::assertSame(CrosspostQueue::REASON_REJECTED, $store->rows[1]['lasterror']);
        self::assertSame(0, $store->rows[1]['attempts']);
    }

    public function test_a_429_schedules_the_next_attempt_from_retry_after(): void
    {
        [$svc, $store, , $box] = $this->env([new Response(429, ['Retry-After' => '120'])]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        self::assertSame('failed', $store->rows[1]['state']);
        self::assertGreaterThan(time() + 100, $store->rows[1]['nextattempt']);
        self::assertSame(0, $store->rows[1]['attempts']);
    }

    public function test_the_worker_drains_a_retry_and_reports_its_counters(): void
    {
        [$svc, $store, , $box] = $this->env([new Response(503), self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());
        self::assertSame('failed', $store->rows[1]['state']);

        $store->rows[1]['nextattempt'] = 0;
        $summary = $svc->processCrossposts(20);

        self::assertSame(1, $summary['claimed']);
        self::assertSame(1, $summary['sent']);
        self::assertSame(0, $summary['failed']);
        self::assertSame('sent', $store->rows[1]['state']);
    }

    public function test_approval_mode_pauses_retries_that_would_rebuild_unreviewed_content(): void
    {
        [$svc, $store, $log, $box] = $this->env([new Response(503), self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Previously published', 'public');
        $svc->publishActivity(self::activity('Create', 42), $box->actor());
        self::assertSame('failed', $store->rows[1]['state']);

        $box->modx->config['activitypub.require_approval'] = true;
        $box->modx->resources[42]->set('pagetitle', 'Unreviewed edit');
        $store->rows[1]['nextattempt'] = 0;
        $summary = $svc->processCrossposts(20);

        self::assertSame(0, $summary['claimed']);
        self::assertSame('failed', $store->rows[1]['state']);
        self::assertCount(1, $log->requests);
    }

    // --- outbound approval: hold, review, approve the exact snapshot ------

    public function test_approval_holds_a_new_post_with_a_snapshot_and_sends_nothing(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->credential(self::TOKEN);
        $box->resource(42, 'Reviewed title', 'public');

        $row = $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');
        $svc->publishActivity($row, $box->actor());

        self::assertSame(0, (int)$row->get('approved'));
        $snapshot = json_decode((string)$row->get('snapshot'), true);
        self::assertSame('Reviewed title', $snapshot['activity']['object']['name']);
        self::assertSame('public', $snapshot['audience']);
        self::assertStringContainsString('Reviewed title', $snapshot['crosspost']['status']);
        self::assertSame([], $this->seam->deliveries);
        self::assertSame([], $store->rows);
        self::assertSame([], $log->all());
    }

    public function test_approval_federates_the_reviewed_snapshot_not_a_later_edit(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->credential(self::TOKEN);
        $box->resource(42, 'Reviewed title', 'public');
        $row = $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');
        $hash = $svc->approvalPreview($row)['hash'];

        // edited on the site after the moderator opened the review, but the
        // pending row was not re-saved (no new publish event yet)
        $box->modx->resources[42]->set('pagetitle', 'Live edit nobody reviewed');

        self::assertNull($svc->approveActivity((int)$row->get('id'), $hash));
        self::assertSame(1, (int)$row->get('approved'));
        self::assertCount(1, $this->seam->deliveries);
        self::assertSame('sent', $store->rows[1]['state']);
        $form = [];
        parse_str((string)$log->requests[0]->getBody(), $form);
        self::assertStringContainsString('Reviewed title', $form['status']);
        self::assertStringNotContainsString('Live edit', $form['status']);
    }

    public function test_a_stale_review_hash_approves_nothing(): void
    {
        [$svc, $store, $log, $box] = $this->env([self::statusResponse()]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->resource(42, 'First version', 'public');
        $row = $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');
        $hash = $svc->approvalPreview($row)['hash'];

        // a second save refreshes the pending snapshot under review
        $box->modx->resources[42]->set('pagetitle', 'Second version');
        $again = $svc->createActivityRow(42, $box->actor(), 'Update', 'Note', 'public');

        self::assertSame($row->get('id'), $again->get('id'), 'one pending row per post');
        self::assertCount(1, $box->modx->activities);
        self::assertSame('changed', $svc->approveActivity((int)$row->get('id'), $hash));
        self::assertSame(0, (int)$row->get('approved'));
        self::assertSame([], $this->seam->deliveries);
    }

    public function test_reject_removes_only_a_pending_row(): void
    {
        [$svc, , , $box] = $this->env([]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->resource(42, 'Rejected', 'public');
        $row = $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');

        self::assertNull($svc->rejectActivity((int)$row->get('id')));
        self::assertSame([], array_values($box->modx->activities));

        $box->modx->config['activitypub.require_approval'] = false;
        $approved = $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');
        self::assertSame('not_held', $svc->rejectActivity((int)$approved->get('id')));
    }

    public function test_a_retraction_drops_the_pending_review_and_is_never_held(): void
    {
        [$svc, , , $box] = $this->env([]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->resource(42, 'Withdrawn', 'public');
        $svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public');

        $delete = $svc->createActivityRow(42, $box->actor(), 'Delete', 'Tombstone');

        $rows = array_values($box->modx->activities);
        self::assertCount(1, $rows);
        self::assertSame('Delete', $rows[0]->get('action'));
        self::assertSame(1, (int)$delete->get('approved'));
        $svc->publishActivity($delete, $box->actor());
        self::assertCount(1, $this->seam->deliveries);
    }

    public function test_approval_mode_without_the_schema_writes_nothing(): void
    {
        [$svc, , , $box] = $this->env([]);
        $box->modx->config['activitypub.require_approval'] = true;
        $box->modx->connect();
        $box->modx->pdo->existingColumns = ['approved'];
        $box->resource(42, 'No snapshot column', 'public');

        self::assertNull($svc->createActivityRow(42, $box->actor(), 'Create', 'Note', 'public'));
        self::assertSame([], $box->modx->activities);
    }

    public function test_the_worker_releases_a_stale_lease_before_claiming(): void
    {
        [$svc, $store, , $box] = $this->env([self::statusResponse()]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $store->insert([
            'actor' => 1,
            'service' => 'mastodon',
            'kind' => 'resource',
            'target' => 42,
            'action' => 'create',
            'state' => 'pending',
            'attempts' => 0,
            'nextattempt' => 0,
            'lockeduntil' => time() - 1000,
            'createdon' => time(),
        ]);

        $summary = $svc->processCrossposts(20);

        self::assertSame(1, $summary['released']);
        self::assertSame(1, $summary['sent']);
        self::assertNull($store->rows[1]['lockeduntil']);
    }

    public function test_a_failure_never_leaks_the_token_into_the_log(): void
    {
        [$svc, , , $box] = $this->env([new Response(503)]);
        $box->credential(self::TOKEN);
        $box->resource(42, 'Hello', 'public');

        $svc->publishActivity(self::activity('Create', 42), $box->actor());

        $log = implode("\n", $box->modx->messages());
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString('Bearer', $log);
        self::assertStringNotContainsString('Authorization', $log);
    }
}

/**
 * The one environment of the cross-post tests: a site modx with an
 * encryption key, an actor, a credential row and the resource/status stores.
 */
final class FakeModxBox
{
    public \MatDave\ActivityPub\Tests\Support\FakeModx $modx;
    private ?FakeCredential $credential = null;

    public function __construct()
    {
        $this->modx = Seeds::modx([
            'activitypub.secret_key' => base64_encode(str_repeat('k', 32)),
            'activitypub.attribution' => 'site',
        ]);
        $actor = Seeds::actor($this->modx, \MatDave\ActivityPub\Tests\Support\Keys::generate(), 'alice', 1);
        $this->modx->actors[] = $actor;
    }

    public function actor(): Actor
    {
        return $this->modx->actors[0];
    }

    /** @param array<string, mixed> $meta */
    public function credential(string $token, array $meta = []): FakeCredential
    {
        $sealed = (new SecretBox($this->modx))->encrypt($token);
        $row = new FakeCredential([
            'actor' => 1,
            'service' => 'mastodon',
            'secret' => (string)$sealed,
            'meta' => (string)json_encode($meta + [
                'instance' => 'mastodon.social',
                'account_id' => '42',
                'acct' => 'alice',
                'username' => 'alice',
                'display_name' => 'Alice',
                'avatar' => '',
                'enabled' => true,
            ]),
            'verifiedon' => time(),
            'createdon' => time(),
        ]);
        $row->modx = $this->modx;
        $this->modx->credentials[] = $row;
        $this->credential = $row;

        return $row;
    }

    public function credentialRow(): FakeCredential
    {
        return $this->credential;
    }

    public function resource(int $id, string $title, string $audience): string
    {
        $row = Seeds::addResourceRow($this->modx, $id, ['pagetitle' => $title]);
        $data = new FakeResourceData(['resource' => $id, 'audience' => $audience, 'hashtags' => '']);
        $data->modx = $this->modx;
        $this->modx->resourceData[$id] = $data;

        return rtrim((string)$this->modx->getOption('site_url'), '/') . '/r' . $id;
    }

    public function status(int $id, string $content, string $audience): void
    {
        $row = new FakeStatus(['id' => $id, 'actor' => 1, 'content' => $content, 'audience' => $audience]);
        $row->modx = $this->modx;
        $this->modx->statuses[] = $row;
    }
}
