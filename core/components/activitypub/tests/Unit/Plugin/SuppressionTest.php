<?php

namespace MatDave\ActivityPub\Tests\Unit\Plugin;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The no-op Update suppression (the contenthash column): the same-hash save
 * writes no row and delivers nothing (stable across repeats and an
 * editedon bump), a changed input federates the Update again (title,
 * rendered content, permalink/alias url, audience, stored hashtags), the
 * pre-0.6.0 NULL-hash rows cannot match (the first save after the upgrade
 * federates one Update and stores the hash, the second is suppressed), a
 * Create is never suppressed and carries the hash the next save compares,
 * a Delete is never suppressed, carries no hash and removes the resource's
 * ap_resource row, the newest Create/Update row decides, the suppression
 * composes with the per-request dedupe marker instead of fighting it, and
 * ActivityBuilder::contentSignature() derives from the inputs with the
 * volatile timestamps never leaking (and an unrenderable input hashing as
 * empty).
 *
 * Port of tests/ap_suppression_test.php — one test method per old check(),
 * the old label named in a comment on the matching assertion. The permalink
 * follows the alias, so the fake modX makes makeUrl() alias-aware.
 */
final class SuppressionTest extends TestCase
{
    public const SITE = 'https://social.mysite.tld';
    /** The actor id ensureSiteActor() assigns here (the first actor). */
    private const ACTOR_ID = 100;

    private static ConditionModx $modx;
    private static SeamDelivery $delivery;

    /** The alias-aware permalink: the modX of this harness family. */
    private static function newModx(): ConditionModx
    {
        return new class extends ConditionModx {
            public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = [])
            {
                foreach ($this->resources as $resource) {
                    if ((int)$resource->get('id') === (int)$id) {
                        return SuppressionTest::SITE . '/' . ($resource->get('alias') ?: $id);
                    }
                }
                return SuppressionTest::SITE . '/r' . $id;
            }
        };
    }

    private static function env(): ConditionModx
    {
        $m = self::newModx();
        $m->config = [
            'site_url' => self::SITE . '/',
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'site admin',
            'activitypub.templates' => '',
        ];
        $m->users[] = ['id' => 1, 'username' => 'admin'];
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        self::$delivery = new SeamDelivery($m);
        $svc->setDelivery(self::$delivery);
        $m->services->items['activitypub'] = $svc;
        return self::$modx = $m;
    }

    private static function service(): Service
    {
        return self::$modx->services->get('activitypub');
    }

    /** A save/delete/publish event with the form POST the tab would send. */
    private static function runEvent(ConditionModx $modx, string $event, array $properties, array $post = [])
    {
        $_POST = $post;
        $modx->event->name = $event;
        try {
            return PluginEvent::run($modx, $properties);
        } finally {
            $_POST = [];
        }
    }

    /** Publish the resource once (the Create), returning the fake resource. */
    private static function publish(ConditionModx $m, $resource): void
    {
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);
    }

    /** @return string[] the actions of the stored rows */
    private static function actions(ConditionModx $m): array
    {
        return array_map(fn ($a) => $a->get('action'), $m->activities);
    }

    private static function resource(array $data = []): \MatDave\ActivityPub\Tests\Support\Fakes\FakeResource
    {
        return Seeds::resource($data + [
            'alias' => 'hello',
            'context_key' => 'web',
            'template' => 1,
            'createdby' => 1,
        ]);
    }

    // --- 1. the same-hash save is suppressed -------------------------------

    /** 1 the publish federates the Create */
    public function test_the_publish_federates_the_create(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::assertSame(['Create'], self::actions($m));
    }

    /** 1 the Create is delivered */
    public function test_the_create_is_delivered(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 1 the unchanged save writes no row */
    public function test_the_unchanged_save_writes_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::publish($m, $resource);
        self::assertSame(['Create'], self::actions($m));
    }

    /** 1 the unchanged save delivers nothing */
    public function test_the_unchanged_save_delivers_nothing(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::publish($m, $resource);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 1 the third unchanged save writes no row */
    public function test_the_third_unchanged_save_writes_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::publish($m, $resource);
        self::publish($m, $resource);
        self::assertSame(['Create'], self::actions($m));
    }

    /** 1 the Create row carries the hash */
    public function test_the_create_row_carries_the_hash(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::assertSame(32, strlen((string)$m->activities[0]->get('contenthash')));
    }

    /** 1 the editedon bump writes no row */
    public function test_the_editedon_bump_writes_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('editedon', 9999);
        self::publish($m, $resource);
        self::assertSame(['Create'], self::actions($m));
    }

    // --- 2. a changed input federates the Update ---------------------------

    /** 2 the title change federates */
    public function test_the_title_change_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('pagetitle', 'Hello changed');
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    /** 2 the Update is delivered */
    public function test_the_update_is_delivered(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('pagetitle', 'Hello changed');
        self::publish($m, $resource);
        self::assertSame(2, count(self::$delivery->deliveries));
    }

    /** 2 the Update row carries the new hash (32 characters; the old check
     *  compared the hash with itself, which was always true) */
    public function test_the_update_row_carries_the_new_hash(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('pagetitle', 'Hello changed');
        self::publish($m, $resource);
        self::assertSame(32, strlen((string)$m->activities[1]->get('contenthash')));
    }

    /** 2 the alias change federates */
    public function test_the_alias_change_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('alias', 'hello-renamed');
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    /** 2 the audience change federates */
    public function test_the_audience_change_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    /** 2 the audience change re-addresses the row */
    public function test_the_audience_change_re_addresses_the_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame(0, $m->activities[1]->get('public'));
    }

    /** 2 an audience change re-addresses every served row of the post */
    public function test_the_audience_change_re_addresses_the_served_documents(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $create = $m->activities[0];

        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);

        self::assertCount(2, $m->activities);
        self::assertCount(2, self::$delivery->deliveries);
        $builder = new ActivityBuilder($m);
        foreach ($m->activities as $row) {
            $document = $builder->buildActivity($row, $m->services->get('activitypub')->ownerUri($row->getOne('Actor')));
            self::assertSame([self::resourceOwner() . '/followers'], $document['to']);
            self::assertSame([], $document['cc']);
            self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $document['to']);
            self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $document['cc']);
            self::assertSame([self::resourceOwner() . '/followers'], $document['object']['to']);
        }
        self::assertTrue((new AccessControl($m))->isAudienceRestricted($create));
    }

    /** 2 a resource tombstone after an audience change keeps the public form */
    public function test_a_tombstone_after_an_audience_change_uses_the_public_form(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);
        $resource->set('deleted', 1);
        self::runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);

        $delete = $m->activities[1];
        self::assertSame('Delete', (string)$delete->get('action'));
        self::assertSame(1, (int)$delete->get('public'));
        $document = (new ActivityBuilder($m))->buildActivity(
            $delete,
            $m->services->get('activitypub')->ownerUri($delete->getOne('Actor')),
        );
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], $document['to']);
        self::assertSame([self::resourceOwner() . '/followers'], $document['cc']);
    }

    /** The site actor owner URI of this harness. */
    private static function resourceOwner(): string
    {
        return self::SITE . '/activitypub/users/site-admin';
    }

    /** 2 the hashtags change federates */
    public function test_the_hashtags_change_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'webdev',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    /** 2 the content change federates */
    public function test_the_content_change_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource(['content' => 'First']);
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('content', 'Second');
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    // --- 3. the pre-0.6.0 rows carry no hash -------------------------------

    /** 3 the first save after the upgrade federates one Update */
    public function test_the_first_save_after_the_upgrade_federates_one_update(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        // a legacy Create row without a hash (written before the 0.6.0 column)
        $m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 500, 'contenthash' => null]);
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    /** 3 the federated Update stores the hash */
    public function test_the_federated_update_stores_the_hash(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        $m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 500, 'contenthash' => null]);
        self::publish($m, $resource);
        self::assertSame(32, strlen((string)$m->activities[1]->get('contenthash')));
    }

    /** 3 the second save after the upgrade is suppressed */
    public function test_the_second_save_after_the_upgrade_is_suppressed(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        $m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 500, 'contenthash' => null]);
        self::publish($m, $resource);
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update'], self::actions($m));
    }

    // --- 4. Create and Delete are never suppressed -------------------------

    /** 4 the first publish federates the Create */
    public function test_the_first_publish_federates_the_create(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::assertSame(['Create'], self::actions($m));
    }

    /** 4 the Create is delivered */
    public function test_the_first_create_is_delivered(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 4 the delete federates the Tombstone */
    public function test_the_delete_federates_the_tombstone(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('deleted', 1);
        self::runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);
        self::assertSame(['Create', 'Delete'], self::actions($m));
    }

    /** 4 the Delete row carries no hash */
    public function test_the_delete_row_carries_no_hash(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('deleted', 1);
        self::runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);
        self::assertNull($m->activities[1]->get('contenthash'));
    }

    /** 4 the Delete is delivered */
    public function test_the_delete_is_delivered(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('deleted', 1);
        self::runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);
        self::assertSame(2, count(self::$delivery->deliveries));
    }

    /** 4 the settings row is removed */
    public function test_the_settings_row_is_removed(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::publish($m, $resource);
        $resource->set('deleted', 1);
        self::runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);
        self::assertSame(0, count($m->resourceData));
    }

    // --- 5. the newest row wins, the marker composes -----------------------

    /** 5 the newer row decides the suppression */
    public function test_the_newer_row_decides_the_suppression(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        $builder = new ActivityBuilder($m);
        // an older Create with the current signature, a newer Update with a
        // different one: the newest row decides, the save federates again
        $m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 500, 'contenthash' => $builder->contentSignature($resource, 'public')]);
        $m->activities[] = new FakeActivity(['id' => 8, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 900, 'contenthash' => 'older-hash-not-matching']);
        self::publish($m, $resource);
        self::assertSame(['Create', 'Update', 'Update'], self::actions($m));
    }

    /** 5 the saved Update carries the matching hash */
    public function test_the_saved_update_carries_the_matching_hash(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        $builder = new ActivityBuilder($m);
        $m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 500, 'contenthash' => $builder->contentSignature($resource, 'public')]);
        $m->activities[] = new FakeActivity(['id' => 8, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID, 'createdon' => 900, 'contenthash' => 'older-hash-not-matching']);
        self::publish($m, $resource);
        self::assertSame($builder->contentSignature($resource, 'public'), $m->activities[2]->get('contenthash'));
    }

    /** 5 form and tree in one request stay one row */
    public function test_form_and_tree_in_one_request_stay_one_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        $m->resources[42] = $resource;
        self::runEvent($m, 'OnDocFormSave', ['mode' => 'new', 'id' => 42, 'resource' => $resource], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => '',
            'activitypub_exclude' => '0',
        ]);
        self::runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    // --- 6. the signature derives from the inputs --------------------------

    /** 6 the signature is stable for the same inputs */
    public function test_the_signature_is_stable_for_the_same_inputs(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertSame($base, $builder->contentSignature($resource, 'public', ['web']));
    }

    /** 6 the title changes the signature */
    public function test_the_title_changes_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertTrue($builder->contentSignature(Seeds::resource(['alias' => 'hello', 'context_key' => 'web', 'template' => 1, 'createdby' => 1, 'pagetitle' => 'Other']), 'public', ['web']) !== $base);
    }

    /** 6 the content changes the signature */
    public function test_the_content_changes_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertTrue($builder->contentSignature(Seeds::resource(['alias' => 'hello', 'context_key' => 'web', 'template' => 1, 'createdby' => 1, 'content' => 'Other']), 'public', ['web']) !== $base);
    }

    /** 6 the url changes the signature */
    public function test_the_url_changes_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        $resource->set('alias', 'renamed');
        self::assertTrue($builder->contentSignature($resource, 'public', ['web']) !== $base);
        $resource->set('alias', 'hello');
    }

    /** 6 the audience changes the signature */
    public function test_the_audience_changes_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertTrue($builder->contentSignature($resource, 'followers', ['web']) !== $base);
    }

    /** 6 the tags change the signature */
    public function test_the_tags_change_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertTrue($builder->contentSignature($resource, 'public', ['other']) !== $base);
    }

    /** 6 the sensitive flag changes the signature */
    public function test_the_sensitive_flag_changes_the_signature(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        self::assertTrue($builder->contentSignature($resource, 'public', ['web'], true) !== $base);
    }

    /** 6 the editedon never leaks into the hash */
    public function test_the_editedon_never_leaks_into_the_hash(): void
    {
        self::env();
        $resource = self::resource();
        self::$modx->resources[42] = $resource;
        $builder = new ActivityBuilder(self::$modx);
        $base = $builder->contentSignature($resource, 'public', ['web']);
        $resource->set('editedon', 8888);
        self::assertSame($base, $builder->contentSignature($resource, 'public', ['web']));
    }

    /** 6 a broken content hashes without fataling */
    public function test_a_broken_content_hashes_without_fataling(): void
    {
        self::env();
        $broken = new class extends \MatDave\ActivityPub\Tests\Support\Fakes\FakeResource {
            public function parseContent($data = []): string
            {
                throw new \RuntimeException('broken');
            }
        };
        $builder = new ActivityBuilder(self::$modx);
        self::assertSame(32, strlen($builder->contentSignature($broken, 'public', [])));
    }
}
