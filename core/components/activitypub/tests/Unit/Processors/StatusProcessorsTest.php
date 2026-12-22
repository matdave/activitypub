<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Status\Create as StatusCreate;
use MatDave\ActivityPub\Processors\Status\Delete as StatusDelete;
use MatDave\ActivityPub\Processors\Status\Get as StatusGet;
use MatDave\ActivityPub\Processors\Status\GetList as StatusGetList;
use MatDave\ActivityPub\Processors\Status\Update as StatusUpdate;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use MatDave\ActivityPub\Utils\StatusContent;
use PHPUnit\Framework\TestCase;

/**
 * The self-service status processors: create/update/delete always act as the
 * caller's own actor, the audience and content rules are the service's, a
 * foreign id is not_found without a write, and the list is scoped, excerpted
 * and newest first. The fixture is alice (user 1, actor 1) and bob (actor 2);
 * alice holds only activitypub_account, so any request filter is ignored.
 */
final class StatusProcessorsTest extends TestCase
{
    /** @return array{0: ConditionModx, 1: Service, 2: \MatDave\ActivityPub\Tests\Support\SeamDelivery} */
    private static function env(): array
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->user = Seeds::user(1, 'alice');
        $modx->permissions = array_fill_keys(Permissions::all(), false);
        $modx->permissions[Permissions::ACCOUNT] = true;

        self::addActor($modx, 1, 1, 'alice');
        self::addActor($modx, 2, 2, 'bob');

        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->modx = $modx;
        $seam = new \MatDave\ActivityPub\Tests\Support\SeamDelivery($modx);
        $service->setDelivery($seam);
        $modx->services->items['activitypub'] = $service;

        $byId = static function (array $rows) {
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row->get('id')] = $row;
            }
            return $map;
        };
        $modx->joinResolvers[Activity::class . '|Actor'] = static fn ($row) => $byId($modx->actors)[(int)$row->get('actor')] ?? null;
        $modx->joinResolvers[Activity::class . '|Resource'] = static fn ($row) => $byId($modx->resources)[(int)$row->get('resource')] ?? null;
        $modx->joinResolvers[Activity::class . '|Status'] = static fn ($row) => $byId($modx->statuses)[(int)$row->get('status')] ?? null;

        return [$modx, $service, $seam];
    }

    private static function addActor(ConditionModx $modx, int $id, int $userId, string $username): FakeActor
    {
        $actor = new FakeActor(['id' => $id, 'user' => $userId, 'username' => $username, 'type' => 'Person']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function seedStatus(ConditionModx $modx, int $id, int $actorId, string $content, string $audience = 'public'): FakeStatus
    {
        $status = new FakeStatus([
            'id' => $id,
            'actor' => $actorId,
            'content' => $content,
            'audience' => $audience,
            'createdon' => 1000,
        ]);
        $status->modx = $modx;
        $modx->statuses[] = $status;
        return $status;
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props = []): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function create(ConditionModx $modx, string $content = 'hello', string $audience = 'public', array $extra = []): array
    {
        return self::runProcessor($modx, StatusCreate::class, $extra + [
            'content' => $content,
            'audience' => $audience,
        ]);
    }

    private static function statusRow(ConditionModx $modx, int $id): ?FakeStatus
    {
        $row = $modx->getObject(\MatDave\ActivityPub\Model\Status::class, ['id' => $id]);
        return $row instanceof FakeStatus ? $row : null;
    }

    // --- create -------------------------------------------------------------

    public function test_create_writes_a_status_and_a_create_row_as_the_own_actor(): void
    {
        [$modx, , $seam] = self::env();

        $response = self::create($modx, 'hello #world');

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->statuses);
        self::assertSame(1, (int)$modx->statuses[0]->get('actor'));
        self::assertCount(1, $modx->activities);
        self::assertSame('Create', (string)$modx->activities[0]->get('action'));
        self::assertSame((int)$modx->statuses[0]->get('id'), (int)$modx->activities[0]->get('status'));
        self::assertSame((int)$modx->statuses[0]->get('id'), (int)$response['object']['id']);
        self::assertSame((int)$modx->activities[0]->get('id'), (int)$response['object']['activity_id']);
        self::assertSame(
            'https://social.mysite.tld/activitypub/users/alice/posts/' . $modx->activities[0]->get('id'),
            $response['object']['uri'],
        );
        self::assertCount(1, $seam->deliveries);
        self::assertSame((int)$modx->activities[0]->get('id'), $seam->deliveries[0]['activity']);
    }

    public function test_create_and_get_preserve_media_attachments_and_descriptions(): void
    {
        [$modx] = self::env();
        $attachments = [['url' => 'assets/image.jpg', 'description' => 'A picture']];

        $created = self::create($modx, '', 'public', ['attachments' => json_encode($attachments)]);
        $response = self::runProcessor($modx, StatusGet::class, ['id' => $created['object']['id']]);

        self::assertTrue($created['success']);
        self::assertSame($attachments, json_decode((string)self::statusRow($modx, (int)$created['object']['id'])->get('attachments'), true));
        self::assertSame($attachments, $response['object']['attachments']);
    }

    public function test_an_attachment_only_update_is_federated_and_omitted_update_data_is_preserved(): void
    {
        [$modx] = self::env();
        $created = self::create($modx, 'hello');
        $attachments = [['url' => '/assets/image.png', 'description' => 'Updated image']];

        $updated = self::runProcessor($modx, StatusUpdate::class, [
            'id' => $created['object']['id'],
            'content' => 'hello',
            'audience' => 'public',
            'attachments' => json_encode($attachments),
        ]);
        $unchanged = self::runProcessor($modx, StatusUpdate::class, [
            'id' => $created['object']['id'],
            'content' => 'hello',
            'audience' => 'public',
        ]);

        self::assertTrue($updated['object']['changed']);
        self::assertFalse($unchanged['object']['changed']);
        self::assertSame($attachments, json_decode((string)self::statusRow($modx, (int)$created['object']['id'])->get('attachments'), true));
        self::assertCount(2, $modx->activities);
    }

    public function test_create_rejects_unsafe_attachment_urls(): void
    {
        [$modx] = self::env();

        $response = self::create($modx, 'hello', 'public', [
            'attachments' => json_encode([['url' => 'javascript:alert(1)', 'description' => 'Unsafe']]),
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_attachments', $response['message']);
        self::assertSame([], $modx->statuses);
    }

    public function test_a_forged_actor_property_is_ignored(): void
    {
        [$modx, , $seam] = self::env();

        $response = self::create($modx, 'as myself', 'public', ['actor' => 2]);

        self::assertTrue($response['success']);
        self::assertSame(1, (int)$modx->statuses[0]->get('actor'));
        self::assertSame(1, (int)$modx->activities[0]->get('actor'));
        self::assertSame(1, $seam->deliveries[0]['actor']);
    }

    public function test_create_without_an_actor_fails_cleanly(): void
    {
        [$modx, , $seam] = self::env();
        $modx->actors = array_values(array_filter($modx->actors, fn ($actor) => (int)$actor->get('id') === 2));

        $response = self::create($modx, 'orphan');

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_no_actor', $response['message']);
        self::assertSame([], $modx->statuses);
        self::assertSame([], $modx->activities);
        self::assertSame([], $seam->deliveries);
    }

    public function test_create_rejects_an_unknown_audience(): void
    {
        [$modx, , $seam] = self::env();

        $response = self::create($modx, 'hello', 'everyone');

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_audience', $response['message']);
        self::assertSame([], $modx->statuses);
        self::assertSame([], $seam->deliveries);
    }

    public function test_create_rejects_empty_and_oversize_content(): void
    {
        [$modx] = self::env();

        $empty = self::create($modx, '   ');
        $long = self::create($modx, str_repeat('a', StatusContent::MAX_LENGTH + 1));

        self::assertSame('activitypub.status.err_empty', $empty['message']);
        self::assertSame('activitypub.status.err_too_long', $long['message']);
        self::assertSame([], $modx->statuses);
        self::assertSame([], $modx->activities);
    }

    // --- update -------------------------------------------------------------

    public function test_update_with_identical_content_reports_no_change_and_writes_no_row(): void
    {
        [$modx, , $seam] = self::env();
        $created = self::create($modx, 'hello', 'public');

        $response = self::runProcessor($modx, StatusUpdate::class, [
            'id' => $created['object']['id'],
            'content' => 'hello',
            'audience' => 'public',
        ]);

        self::assertTrue($response['success']);
        self::assertFalse($response['object']['changed']);
        self::assertSame('activitypub.status.msg_unchanged', $response['message']);
        self::assertCount(1, $modx->activities, 'no Update row for identical content and audience');
        self::assertCount(1, $seam->deliveries, 'no delivery for identical content and audience');
    }

    public function test_a_changed_update_writes_one_update_row_and_delivers_it(): void
    {
        [$modx, , $seam] = self::env();
        $created = self::create($modx, 'first', 'public');

        $response = self::runProcessor($modx, StatusUpdate::class, [
            'id' => $created['object']['id'],
            'content' => 'second',
            'audience' => 'followers',
        ]);

        self::assertTrue($response['success']);
        self::assertTrue($response['object']['changed']);
        self::assertCount(2, $modx->activities);
        self::assertSame('Update', (string)$modx->activities[1]->get('action'));
        self::assertCount(2, $seam->deliveries);
        self::assertSame((int)$modx->activities[1]->get('id'), $seam->deliveries[1]['activity']);
        self::assertSame('followers', (string)self::statusRow($modx, (int)$created['object']['id'])->get('audience'));
    }

    public function test_update_of_another_actors_status_is_denied_and_unchanged(): void
    {
        [$modx] = self::env();
        $bob = self::seedStatus($modx, 900, 2, 'bob secret');

        $response = self::runProcessor($modx, StatusUpdate::class, [
            'id' => 900,
            'content' => 'hijacked',
            'audience' => 'public',
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_nfs', $response['message']);
        self::assertSame('bob secret', (string)$bob->get('content'));
        self::assertSame([], $modx->activities);
    }

    public function test_an_update_with_an_unknown_audience_writes_nothing(): void
    {
        [$modx] = self::env();
        $created = self::create($modx, 'hello');

        $response = self::runProcessor($modx, StatusUpdate::class, [
            'id' => $created['object']['id'],
            'content' => 'hello',
            'audience' => 'everyone',
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_audience', $response['message']);
        self::assertCount(1, $modx->activities);
    }

    public function test_a_caller_without_an_actor_cannot_update_delete_or_list(): void
    {
        [$modx] = self::env();
        self::seedStatus($modx, 904, 1, 'orphan');
        $modx->actors = array_values(array_filter($modx->actors, fn ($actor) => (int)$actor->get('id') === 2));

        $update = self::runProcessor($modx, StatusUpdate::class, ['id' => 904, 'content' => 'x']);
        $delete = self::runProcessor($modx, StatusDelete::class, ['id' => 904]);
        $list = self::runProcessor($modx, StatusGetList::class);

        self::assertSame('activitypub.status.err_no_actor', $update['message']);
        self::assertSame('activitypub.status.err_no_actor', $delete['message']);
        self::assertSame([], $list['results'] ?? []);
        self::assertSame('orphan', (string)self::statusRow($modx, 904)->get('content'));
    }

    // --- delete -------------------------------------------------------------

    public function test_delete_writes_one_tombstone_and_a_repeat_is_a_no_op(): void
    {
        [$modx, , $seam] = self::env();
        $created = self::create($modx, 'goodbye');

        $first = self::runProcessor($modx, StatusDelete::class, ['id' => $created['object']['id']]);
        $second = self::runProcessor($modx, StatusDelete::class, ['id' => $created['object']['id']]);

        self::assertTrue($first['success']);
        self::assertFalse($first['object']['already']);
        self::assertTrue($second['success']);
        self::assertTrue($second['object']['already']);
        self::assertSame('activitypub.status.msg_already_deleted', $second['message']);
        self::assertCount(2, $modx->activities);
        self::assertSame('Delete', (string)$modx->activities[1]->get('action'));
        self::assertSame('Tombstone', (string)$modx->activities[1]->get('type'));
        self::assertCount(2, $seam->deliveries);
    }

    public function test_delete_of_another_actors_status_is_denied_and_unchanged(): void
    {
        [$modx] = self::env();
        $bob = self::seedStatus($modx, 901, 2, 'bob secret');

        $response = self::runProcessor($modx, StatusDelete::class, ['id' => 901]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.status.err_nfs', $response['message']);
        self::assertSame('bob secret', (string)$bob->get('content'));
        self::assertSame([], $modx->activities);
        self::assertSame([], $modx->deliveries);
    }

    // --- reads --------------------------------------------------------------

    public function test_getlist_returns_only_the_callers_statuses(): void
    {
        [$modx] = self::env();
        self::create($modx, 'mine');
        self::seedStatus($modx, 902, 2, 'bob secret');

        $response = self::runProcessor($modx, StatusGetList::class, ['actor' => 2]);
        $rows = $response['results'] ?? [];

        self::assertCount(1, $rows);
        self::assertSame((int)$modx->statuses[0]->get('id'), (int)$rows[0]['id']);
        self::assertSame('mine', $rows[0]['excerpt']);
        self::assertArrayNotHasKey('content', $rows[0], 'the list serves only an excerpt');
    }

    public function test_getlist_excludes_a_deleted_status_and_is_newest_first(): void
    {
        [$modx] = self::env();
        $first = self::create($modx, 'first');
        $second = self::create($modx, 'second');

        $rows = self::runProcessor($modx, StatusGetList::class)['results'] ?? [];
        self::assertSame(
            [(int)$second['object']['id'], (int)$first['object']['id']],
            array_map(fn ($row) => (int)$row['id'], $rows),
        );

        self::runProcessor($modx, StatusDelete::class, ['id' => $second['object']['id']]);

        $rows = self::runProcessor($modx, StatusGetList::class)['results'] ?? [];
        self::assertSame([(int)$first['object']['id']], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    public function test_getlist_is_paged(): void
    {
        [$modx] = self::env();
        self::create($modx, 'one');
        self::create($modx, 'two');
        self::create($modx, 'three');

        $response = self::runProcessor($modx, StatusGetList::class, ['start' => 1, 'limit' => 1]);
        $rows = $response['results'] ?? [];

        self::assertSame(3, (int)($response['total'] ?? 0));
        self::assertCount(1, $rows);
        self::assertSame('two', $rows[0]['excerpt']);
    }

    public function test_get_serves_the_full_content_of_own_statuses_only(): void
    {
        [$modx] = self::env();
        $created = self::create($modx, "line one\n\nline two");
        self::seedStatus($modx, 903, 2, 'bob secret');

        $own = self::runProcessor($modx, StatusGet::class, ['id' => $created['object']['id']]);
        $foreign = self::runProcessor($modx, StatusGet::class, ['id' => 903]);

        self::assertTrue($own['success']);
        self::assertSame("line one\n\nline two", $own['object']['content']);
        self::assertFalse($foreign['success']);
        self::assertSame('activitypub.status.err_nfs', $foreign['message']);
    }

    // --- the status row in the activity grid --------------------------------

    public function test_the_activity_grid_serves_an_excerpt_for_status_rows(): void
    {
        [$modx] = self::env();
        self::create($modx, 'a status body that is shown as an excerpt');

        $response = self::runProcessor($modx, ActivityGetList::class);
        $rows = $response['results'] ?? [];

        self::assertCount(1, $rows);
        self::assertSame('a status body that is shown as an excerpt', $rows[0]['status_excerpt']);
        self::assertArrayNotHasKey('status_content', $rows[0]);
        self::assertSame('public', $rows[0]['status_audience']);
    }

    // --- end to end ---------------------------------------------------------

    public function test_create_update_delete_is_visible_in_the_lists_throughout(): void
    {
        [$modx, , $seam] = self::env();

        $created = self::create($modx, 'first');
        $id = (int)$created['object']['id'];
        self::assertSame([$id], array_map(fn ($row) => (int)$row['id'], self::runProcessor($modx, StatusGetList::class)['results'] ?? []));
        self::assertSame([$id], array_map(fn ($row) => (int)$row['status'] ?? 0, self::runProcessor($modx, ActivityGetList::class)['results'] ?? []));

        $updated = self::runProcessor($modx, StatusUpdate::class, ['id' => $id, 'content' => 'second', 'audience' => 'public']);
        self::assertTrue($updated['object']['changed']);
        $activities = self::runProcessor($modx, ActivityGetList::class)['results'] ?? [];
        self::assertSame(['Update', 'Create'], array_column($activities, 'action'));
        self::assertCount(2, $seam->deliveries);

        $deleted = self::runProcessor($modx, StatusDelete::class, ['id' => $id]);
        self::assertTrue($deleted['success']);
        $activities = self::runProcessor($modx, ActivityGetList::class)['results'] ?? [];
        self::assertSame(['Delete', 'Update', 'Create'], array_column($activities, 'action'));
        self::assertSame('Tombstone', $activities[0]['type']);
        self::assertSame([], self::runProcessor($modx, StatusGetList::class)['results'] ?? []);
        self::assertCount(3, $seam->deliveries);
    }
}
