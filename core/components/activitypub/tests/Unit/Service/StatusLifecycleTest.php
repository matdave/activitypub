<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MatDave\ActivityPub\Utils\StatusContent;
use PHPUnit\Framework\TestCase;

/**
 * The status lifecycle: Create writes one status and one Create row and
 * delivers it; an identical Update writes and delivers nothing; a changed
 * Update writes one Update row; Delete writes a Tombstone and retracts the
 * post from the outbox; a repeated Delete does not duplicate. The resource
 * XOR status invariant is enforced on every row write.
 */
final class StatusLifecycleTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    /** @return array{0: QueryApplyingModx, 1: \MatDave\ActivityPub\Model\Actor, 2: Service, 3: SeamDelivery} */
    private static function env(): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL, 'cultureKey' => 'en']);
        $modx->cacheManager = new FakeCacheManager();
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $seam = new SeamDelivery($modx);
        $svc->setDelivery($seam);
        return [$modx, $actor, $svc, $seam];
    }

    private static function create(Service $svc, string $content = 'hello #world', string $audience = 'public'): \MatDave\ActivityPub\Model\Status
    {
        $status = $svc->createStatus(1, self::OWNER, $content, $audience);
        self::assertNotNull($status);
        return $status;
    }

    // --- create ---------------------------------------------------------------

    public function test_create_writes_one_status_and_one_create_row(): void
    {
        [$modx, , $svc, $seam] = self::env();

        $status = self::create($svc);

        self::assertCount(1, $modx->statuses);
        self::assertCount(1, $modx->activities);
        self::assertSame('Create', (string)$modx->activities[0]->get('action'));
        self::assertSame('Note', (string)$modx->activities[0]->get('type'));
        self::assertSame(0, (int)$modx->activities[0]->get('resource'));
        self::assertSame((int)$status->get('id'), (int)$modx->activities[0]->get('status'));
        self::assertCount(1, $seam->deliveries);
        self::assertSame((int)$modx->activities[0]->get('id'), $seam->deliveries[0]['activity']);
        self::assertSame(0, $seam->deliveries[0]['resource']);
    }

    public function test_create_keeps_the_raw_text_and_stores_the_content_hash(): void
    {
        [$modx, , $svc] = self::env();

        self::create($svc, "raw <b>text</b>\n\nsecond");

        self::assertSame("raw <b>text</b>\n\nsecond", (string)$modx->statuses[0]->get('content'));
        self::assertSame(
            StatusContent::hash("raw <b>text</b>\n\nsecond", 'public'),
            (string)$modx->activities[0]->get('contenthash'),
        );
    }

    /** @return array<string, array{0: string, 1: array{to: array, cc: array, public: int}}> */
    public static function audienceProvider(): array
    {
        $followers = [self::OWNER . '/followers'];
        return [
            'public' => ['public', ['to' => [ActivityBuilder::PUBLIC_AUDIENCE], 'cc' => $followers, 'public' => 1]],
            'unlisted' => ['unlisted', ['to' => $followers, 'cc' => [ActivityBuilder::PUBLIC_AUDIENCE], 'public' => 1]],
            'followers' => ['followers', ['to' => $followers, 'cc' => [], 'public' => 0]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('audienceProvider')]
    public function test_create_addresses_the_audience(string $audience, array $expected): void
    {
        [$modx, , $svc] = self::env();

        self::create($svc, 'hello', $audience);

        $row = $modx->activities[0];
        self::assertSame($expected['to'], json_decode((string)$row->get('to'), true));
        self::assertSame($expected['cc'], json_decode((string)$row->get('cc'), true));
        self::assertSame($expected['public'], (int)$row->get('public'));
        self::assertSame($audience, (string)$modx->statuses[0]->get('audience'));
    }

    public function test_invalid_content_is_refused_without_rows(): void
    {
        [$modx, , $svc, $seam] = self::env();

        self::assertNull($svc->createStatus(1, self::OWNER, '   ', 'public'));
        self::assertNull($svc->createStatus(1, self::OWNER, str_repeat('a', StatusContent::MAX_LENGTH + 1), 'public'));
        self::assertSame([], $modx->statuses);
        self::assertSame([], $modx->activities);
        self::assertSame([], $seam->deliveries);
    }

    public function test_media_description_is_federated_and_attachment_only_update_writes_one_update(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $attachments = [['url' => 'assets/image.jpg', 'description' => 'A picture']];
        $status = $svc->createStatus(1, self::OWNER, 'hello', 'public', $attachments);
        $create = $modx->activities[0];
        $createObject = (new ActivityBuilder($modx))->buildActivity($create, self::OWNER)['object'];

        $updated = $svc->updateStatus(
            1,
            self::OWNER,
            (int)$status->get('id'),
            'hello',
            'public',
            [['url' => 'assets/other.png', 'description' => 'A new picture']]
        );
        $updateObject = (new ActivityBuilder($modx))->buildActivity($modx->activities[1], self::OWNER)['object'];

        self::assertSame([[
            'type' => 'Image',
            'mediaType' => 'image/jpeg',
            'url' => 'https://social.mysite.tld/assets/image.jpg',
            'name' => 'A picture',
        ]], $createObject['attachment']);
        self::assertSame('https://social.mysite.tld/assets/other.png', $updateObject['attachment'][0]['url']);
        self::assertSame('A new picture', $updateObject['attachment'][0]['name']);
        self::assertSame('Update', (string)$modx->activities[1]->get('action'));
        self::assertCount(2, $seam->deliveries);
    }

    public function test_an_unknown_audience_is_refused(): void
    {
        [$modx, , $svc, $seam] = self::env();

        self::assertNull($svc->createStatus(1, self::OWNER, 'hello', 'everyone'));
        self::assertSame([], $modx->statuses);
        self::assertSame([], $seam->deliveries);
    }

    public function test_an_unknown_actor_is_refused(): void
    {
        [$modx, , $svc, $seam] = self::env();

        self::assertNull($svc->createStatus(99, self::OWNER, 'hello', 'public'));
        self::assertSame([], $modx->statuses);
        self::assertSame([], $seam->deliveries);
    }

    public function test_create_is_refused_before_the_status_table_exists(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];

        self::assertNull($svc->createStatus(1, self::OWNER, 'hello', 'public'));
        self::assertSame([], $modx->activities);
        self::assertSame([], $modx->statuses);
        self::assertSame([], $seam->deliveries);
    }

    public function test_create_and_delete_enqueue_and_send_through_the_delivery_queue(): void
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $bob = 'https://remote.example/bob';
        $follower = new FakeFollower(['actor' => 1, 'user' => $bob, 'approved' => 1, 'createdon' => 100]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;
        $store = new MemoryDeliveryQueueStore();
        $delivery = new Delivery($modx, Http::client([
            Http::jsonResponse(Seeds::remoteActorDoc($bob, $bob . '/inbox')),
            new Response(202),
            new Response(202),
        ], $log));
        $delivery->setQueue(new DeliveryQueue($modx, $store));
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery($delivery);

        $status = $svc->createStatus(1, self::OWNER, 'hello', 'public');
        self::assertNotNull($status);
        $create = $modx->activities[0];
        $delete = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        self::assertCount(2, $store->rows);
        $rows = array_values($store->rows);
        self::assertSame(['sent', 'sent'], array_column($rows, 'status'));
        self::assertSame([(int)$create->get('id'), (int)$delete->get('id')], array_column($rows, 'activity'));
        self::assertSame('Create', json_decode((string)$rows[0]['payload'], true)['type']);
        self::assertSame('Note', json_decode((string)$rows[0]['payload'], true)['object']['type']);
        self::assertSame('Delete', json_decode((string)$rows[1]['payload'], true)['type']);
        self::assertSame('Tombstone', json_decode((string)$rows[1]['payload'], true)['object']['type']);
        self::assertSame(2, count($log->posts()));
    }

    // --- update ---------------------------------------------------------------

    public function test_an_identical_content_and_audience_update_writes_no_row_and_delivers_nothing(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc, 'hello #world', 'public');

        $updated = $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'hello #world', 'public');

        self::assertNotNull($updated);
        self::assertCount(1, $modx->activities, 'no Update row for identical content and audience');
        self::assertCount(1, $seam->deliveries, 'no delivery for identical content and audience');
        self::assertSame('public', (string)$status->get('audience'));
        self::assertGreaterThan(0, (int)$status->get('editedon'));
    }

    public function test_an_audience_only_update_writes_one_row_delivers_once_and_serves_the_new_audience(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc, 'hello', 'public');
        $create = $modx->activities[0];

        $updated = $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'hello', 'followers');

        self::assertNotNull($updated);
        self::assertCount(2, $modx->activities, 'an audience-only edit federates one Update');
        self::assertCount(2, $seam->deliveries, 'an audience-only edit delivers once');
        $update = $modx->activities[1];
        self::assertSame('Update', (string)$update->get('action'));
        self::assertSame(0, (int)$update->get('public'));
        self::assertSame([self::OWNER . '/followers'], json_decode((string)$update->get('to'), true));
        self::assertSame([], json_decode((string)$update->get('cc'), true));
        self::assertSame(StatusContent::hash('hello', 'followers'), (string)$update->get('contenthash'));
        self::assertSame((int)$update->get('id'), $seam->deliveries[1]['activity']);
        self::assertSame('followers', (string)$status->get('audience'));

        $builder = new ActivityBuilder($modx);
        foreach ([$create, $update] as $row) {
            $document = $builder->buildActivity($row, self::OWNER);
            self::assertSame([self::OWNER . '/followers'], $document['to']);
            self::assertSame([], $document['cc']);
            self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $document['to']);
            self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $document['cc']);
            self::assertSame([self::OWNER . '/followers'], $document['object']['to']);
            self::assertSame([], $document['object']['cc']);
        }
        self::assertSame('followers', (new Audience($modx))->effectiveAudience($create));
        self::assertTrue((new \MatDave\ActivityPub\Api\AccessControl($modx))->isAudienceRestricted($create));
    }

    public function test_an_audience_only_update_from_followers_to_public_serves_the_public_audience(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc, 'hello', 'followers');
        $create = $modx->activities[0];

        $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'hello', 'public');

        self::assertCount(2, $modx->activities);
        self::assertCount(2, $seam->deliveries);
        $update = $modx->activities[1];
        self::assertSame('Update', (string)$update->get('action'));
        self::assertSame(1, (int)$update->get('public'));
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], json_decode((string)$update->get('to'), true));
        self::assertSame([self::OWNER . '/followers'], json_decode((string)$update->get('cc'), true));

        $document = (new ActivityBuilder($modx))->buildActivity($create, self::OWNER);
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], $document['to']);
        self::assertSame([self::OWNER . '/followers'], $document['cc']);
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], $document['object']['to']);
        self::assertFalse((new \MatDave\ActivityPub\Api\AccessControl($modx))->isAudienceRestricted($create));
    }

    public function test_a_repeated_identical_save_after_an_audience_change_writes_nothing(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc, 'hello', 'public');
        $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'hello', 'followers');

        $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'hello', 'followers');

        self::assertCount(2, $modx->activities);
        self::assertCount(2, $seam->deliveries);
    }

    public function test_a_changed_update_writes_one_update_row_and_delivers_it(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc, 'first', 'public');

        $updated = $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'second', 'public');

        self::assertNotNull($updated);
        self::assertCount(2, $modx->activities);
        $update = $modx->activities[1];
        self::assertSame('Update', (string)$update->get('action'));
        self::assertSame('Note', (string)$update->get('type'));
        self::assertSame((int)$status->get('id'), (int)$update->get('status'));
        self::assertSame(0, (int)$update->get('resource'));
        self::assertSame(StatusContent::hash('second', 'public'), (string)$update->get('contenthash'));
        self::assertCount(2, $seam->deliveries);
        self::assertSame((int)$update->get('id'), $seam->deliveries[1]['activity']);
    }

    public function test_an_update_keeps_the_publication_id_and_renders_the_live_content(): void
    {
        [$modx, , $svc] = self::env();
        $status = self::create($svc, 'first', 'public');
        $create = $modx->activities[0];
        $createdId = (int)$create->get('id');

        $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'second', 'public');
        $update = $modx->activities[1];
        $builder = new ActivityBuilder($modx);

        self::assertSame(ActivityBuilder::postUri(self::OWNER, $createdId), $builder->canonicalUri($update, self::OWNER));
        self::assertSame('<p>second</p>', $builder->buildObject($update, self::OWNER)['content']);
        self::assertSame('ISO(' . $status->get('editedon') . ')', $builder->buildObject($update, self::OWNER)['published']);
    }

    public function test_an_update_refuses_another_actor(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);

        self::assertNull($svc->updateStatus(2, 'https://social.mysite.tld/activitypub/users/dave', (int)$status->get('id'), 'hijack', 'public'));
        self::assertSame('hello #world', (string)$status->get('content'));
        self::assertCount(1, $modx->activities);
        self::assertCount(1, $seam->deliveries);
    }

    // --- delete ---------------------------------------------------------------

    public function test_delete_writes_one_tombstone_and_delivers_it(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc);

        $delete = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        self::assertNotNull($delete);
        self::assertCount(2, $modx->activities);
        self::assertSame('Delete', (string)$delete->get('action'));
        self::assertSame('Tombstone', (string)$delete->get('type'));
        self::assertSame((int)$status->get('id'), (int)$delete->get('status'));
        self::assertSame(0, (int)$delete->get('resource'));
        self::assertNull($delete->get('contenthash'));
        self::assertCount(2, $seam->deliveries);
        self::assertSame((int)$delete->get('id'), $seam->deliveries[1]['activity']);
    }

    public function test_a_tombstone_after_an_audience_change_uses_the_public_form(): void
    {
        [$modx, , $svc] = self::env();
        $status = self::create($svc, 'secret', 'followers');
        $svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'secret', 'public');

        $delete = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        self::assertNotNull($delete);
        self::assertSame(1, (int)$delete->get('public'));
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], json_decode((string)$delete->get('to'), true));
        $document = (new ActivityBuilder($modx))->buildActivity($delete, self::OWNER);
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], $document['to']);
        self::assertSame([self::OWNER . '/followers'], $document['cc']);
        self::assertSame('Tombstone', $document['object']['type']);
    }

    public function test_a_deleted_status_renders_a_tombstone_through_its_create_row(): void
    {
        [$modx, , $svc] = self::env();
        $status = self::create($svc);
        $create = $modx->activities[0];

        $delete = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        $object = (new ActivityBuilder($modx))->buildObject($create, self::OWNER);
        self::assertSame('Tombstone', $object['type']);
        self::assertSame(ActivityBuilder::postUri(self::OWNER, (int)$create->get('id')), $object['id']);
        self::assertArrayNotHasKey('content', $object);
        self::assertSame('ISO(' . $delete->get('createdon') . ')', (new ActivityBuilder($modx))->buildObject($delete, self::OWNER)['published']);
    }

    public function test_a_deleted_status_is_retracted_from_the_outbox(): void
    {
        [$modx, , $svc] = self::env();
        $status = self::create($svc, 'hello #world', 'public');
        $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        $outbox = new Outbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::OWNER . '/outbox'))->withAttribute('alias', 'alice');
        $body = json_decode((string)$outbox->get($request)->getBody(), true);

        self::assertSame(0, $body['totalItems']);
    }

    public function test_a_deleted_status_cannot_be_updated(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc);
        $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        self::assertNull($svc->updateStatus(1, self::OWNER, (int)$status->get('id'), 'resurrect', 'public'));
        self::assertCount(2, $modx->activities);
        self::assertCount(2, $seam->deliveries);
    }

    public function test_a_repeated_delete_writes_and_delivers_nothing(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc);
        $first = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        $second = $svc->deleteStatus(1, self::OWNER, (int)$status->get('id'));

        self::assertSame((int)$first->get('id'), (int)$second->get('id'));
        self::assertCount(2, $modx->activities);
        self::assertCount(2, $seam->deliveries);
    }

    public function test_delete_refuses_another_actor(): void
    {
        [$modx, , $svc, $seam] = self::env();
        $status = self::create($svc);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);

        self::assertNull($svc->deleteStatus(2, 'https://social.mysite.tld/activitypub/users/dave', (int)$status->get('id')));
        self::assertCount(1, $modx->activities);
        self::assertCount(1, $seam->deliveries);
    }

    // --- the invariant --------------------------------------------------------

    public function test_exactly_one_of_resource_or_status_must_be_set(): void
    {
        self::assertFalse(Service::singleTarget(0, 0));
        self::assertTrue(Service::singleTarget(42, 0));
        self::assertTrue(Service::singleTarget(0, 7));
        self::assertFalse(Service::singleTarget(42, 7));
    }

    public function test_create_activity_row_refuses_both_targets_and_neither(): void
    {
        [$modx, $actor, $svc] = self::env();

        self::assertNull($svc->createActivityRow(42, $actor, 'Create', 'Note', 'public', null, 7));
        self::assertNull($svc->createActivityRow(0, $actor));
        self::assertSame([], $modx->activities);
    }

    public function test_a_resource_row_keeps_resource_set_and_status_null(): void
    {
        [$modx, $actor, $svc] = self::env();

        $row = $svc->createActivityRow(42, $actor);

        self::assertInstanceOf(Activity::class, $row);
        self::assertSame(42, (int)$row->get('resource'));
        self::assertNull($row->get('status'));
    }
}
