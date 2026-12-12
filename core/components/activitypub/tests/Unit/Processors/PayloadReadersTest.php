<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Activity\GetPayload as ActivityGetPayload;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Inbound\GetPayload as InboundGetPayload;
use MatDave\ActivityPub\Processors\Outbound\GetList as OutboundGetList;
use MatDave\ActivityPub\Processors\Outbound\GetPayload as OutboundGetPayload;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeOutbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The manager payload viewers ("View payload" in the grid menus): the
 * Inbound\GetPayload single-row reader round-trips the raw stored request
 * body (metadata plus payload_raw, the decoded payload_json and the
 * payload_valid flag — a broken old row is served verbatim with the flag, an
 * empty payload fails gracefully on activitypub.inbound_err_payload_missing),
 * Outbound\GetPayload serves the exact stored delivery bytes verbatim,
 * Activity\GetPayload returns exactly ActivityBuilder::buildActivity() for
 * the same row and owner on both the tombstone path and the full
 * published-post path (rendered content, canonical publication id, the like
 * count from the stored inbounds), the missing-actor and missing-service
 * failures, the login gate on all three readers, the clean
 * *_err_ns/*_err_nfs failures on missing and unknown ids, the GetList
 * redaction regression (the payload column and the joined key material stay
 * out of every grid) and the lexicon/file wiring of the manager window.
 *
 * Port of tests/ap_payload_view_test.php sections 1-8 — one test method per
 * old check(), the old label named in a comment on the matching assertion.
 * Section 9 (the relation-class convention) lives in the Conformance suite:
 * tests/Conformance/SchemaRelationsTest.php.
 */
final class PayloadReadersTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';

    private static ConditionModx $modx;

    private static function env(): ConditionModx
    {
        $m = new ConditionModx();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        $m->services->items['activitypub'] = $svc;

        $byId = static function (array $rows) {
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row->get('id')] = $row;
            }
            return $map;
        };
        $m->joinResolvers[Activity::class . '|Actor'] = static fn ($row) => $byId($m->actors)[(int)$row->get('actor')] ?? null;
        $m->joinResolvers[Activity::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
        $m->joinResolvers[Inbound::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
        $m->joinResolvers[Outbound::class . '|Actor'] = static fn ($row) => $byId($m->actors)[(int)$row->get('actor')] ?? null;

        return self::$modx = $m;
    }

    private static function runP(string $class, ConditionModx $m, array $props = []): array|string
    {
        $m->error->reset();
        return $class::getInstance($m, $class, $props)->run()->response;
    }

    private static function runList(string $class, ConditionModx $m, array $props = []): array
    {
        $response = self::runP($class, $m, $props);
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function login(ConditionModx $m, int $id = 1): FakeUser
    {
        $user = new FakeUser(['id' => $id, 'username' => 'manager' . $id]);
        $m->user = $user;
        return $user;
    }

    private static function addActor(ConditionModx $m, array $data): FakeActor
    {
        $actor = new FakeActor($data);
        $actor->modx = $m;
        if ($actor->get('id') === null) {
            $actor->set('id', count($m->actors) + 1);
        }
        $m->actors[] = $actor;
        return $actor;
    }

    private static function addActivity(ConditionModx $m, array $data): FakeActivity
    {
        $activity = new FakeActivity($data);
        $activity->modx = $m;
        if ($activity->get('id') === null) {
            $activity->set('id', count($m->activities) + 1);
        }
        $m->activities[] = $activity;
        return $activity;
    }

    private static function addInbound(ConditionModx $m, array $data): FakeInbound
    {
        $inbound = new FakeInbound($data);
        $inbound->modx = $m;
        if ($inbound->get('id') === null) {
            $inbound->set('id', count($m->inbounds) + 1);
        }
        $m->inbounds[] = $inbound;
        return $inbound;
    }

    private static function addOutbound(ConditionModx $m, array $data): FakeOutbound
    {
        $outbound = new FakeOutbound($data);
        $outbound->modx = $m;
        if ($outbound->get('id') === null) {
            $outbound->set('id', count($m->outbounds) + 1);
        }
        $m->outbounds[] = $outbound;
        return $outbound;
    }

    private static function addResource(ConditionModx $m, array $data): FakeResource
    {
        $resource = new FakeResource($data);
        if ($resource->get('id') === null) {
            $resource->set('id', count($m->resources) + 1);
        }
        $m->resources[$resource->get('id')] = $resource;
        return $resource;
    }

    // --- 1. the inbound payload reader --------------------------------------

    /** 1a the read succeeds */
    public function test_inbound_payload_read_succeeds(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 1]);
        self::assertTrue(is_array($response) && $response['success']);
    }

    /** 1b the metadata round-trips */
    public function test_inbound_payload_metadata_round_trips(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame([1, 'https://remote.example/bob', 'Like', 'https://social.mysite.tld/posts/42', 100], [$row['id'], $row['actor'], $row['type'], $row['target'], $row['createdon']]);
    }

    /** 1c the stored bytes round-trip */
    public function test_inbound_payload_stored_bytes_round_trip(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame($likeJson, $row['payload_raw']);
    }

    /** 1d the decoded payload is the same document */
    public function test_inbound_payload_decoded_is_the_same_document(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame(json_decode($likeJson, true), $row['payload_json']);
    }

    /** 1e the decode flag is on */
    public function test_inbound_payload_decode_flag_is_on(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertTrue($row['payload_valid']);
    }

    /** 1f the raw column stays off the row */
    public function test_inbound_payload_raw_column_stays_off_the_row(): void
    {
        $m = self::env();
        self::login($m);
        $likeJson = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://remote.example/bob#like-1","type":"Like","actor":"https://remote.example/bob","object":"https://social.mysite.tld/posts/42"}';
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'remoteid' => 'https://remote.example/bob#like-1', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => $likeJson, 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertFalse(isset($row['payload']));
    }

    /** 1g nested json survives */
    public function test_inbound_payload_nested_json_survives(): void
    {
        $m = self::env();
        self::login($m);
        $followJson = '{"type":"Follow","object":{"type":"Actor","actor":"https://remote.example/carol"},"tag":[]}';
        self::addInbound($m, ['id' => 2, 'actor' => 'https://remote.example/carol', 'type' => 'Follow', 'payload' => $followJson, 'createdon' => 200]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 2])['object'];
        self::assertSame(json_decode($followJson, true), $row['payload_json']);
    }

    // --- 2. broken and empty stored payloads ---------------------------------

    /** 2a a broken payload still succeeds */
    public function test_broken_payload_still_succeeds(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '{"type":"Like"', 'createdon' => 100]);
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 1]);
        self::assertTrue(is_array($response) && $response['success']);
    }

    /** 2b the flag marks it invalid */
    public function test_broken_payload_flag_marks_it_invalid(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '{"type":"Like"', 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertFalse($row['payload_valid']);
    }

    /** 2c no decoded object */
    public function test_broken_payload_no_decoded_object(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '{"type":"Like"', 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertNull($row['payload_json']);
    }

    /** 2d the raw text is served verbatim */
    public function test_broken_payload_raw_text_served_verbatim(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '{"type":"Like"', 'createdon' => 100]);
        $row = self::runP(InboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame('{"type":"Like"', $row['payload_raw']);
    }

    /** 2e an empty payload fails gracefully */
    public function test_empty_payload_fails_gracefully(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '', 'createdon' => 100]);
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 1]);
        self::assertFalse($response['success']);
    }

    /** 2f with the new lexicon key */
    public function test_empty_payload_lexicon_key(): void
    {
        $m = self::env();
        self::login($m);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '', 'createdon' => 100]);
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 1]);
        self::assertSame('activitypub.inbound_err_payload_missing', $response['message']);
    }

    // --- 3. the outbound payload reader ---------------------------------------

    private static function outboundEnv(): ConditionModx
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'privatekey' => 'PRIVKEY-1']);
        $likeDoc = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://social.mysite.tld/activitypub/users/site-admin#likes/' . md5('https://remote.example/p/1') . '","type":"Like"}';
        self::addOutbound($m, ['actor' => 1, 'type' => 'Like', 'object' => 'https://remote.example/p/1', 'remoteactor' => 'https://remote.example/bob', 'payload' => $likeDoc, 'createdon' => 300]);
        self::addOutbound($m, ['actor' => 1, 'type' => 'Announce', 'object' => 'https://remote.example/p/2', 'payload' => '', 'createdon' => 400]);
        return $m;
    }

    /** 3a the read succeeds */
    public function test_outbound_payload_read_succeeds(): void
    {
        $m = self::outboundEnv();
        $response = self::runP(OutboundGetPayload::class, $m, ['id' => 1]);
        self::assertTrue(is_array($response) && $response['success']);
    }

    /** 3b the stored delivery bytes are verbatim */
    public function test_outbound_payload_stored_delivery_bytes_verbatim(): void
    {
        $m = self::outboundEnv();
        $row = self::runP(OutboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame('{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://social.mysite.tld/activitypub/users/site-admin#likes/' . md5('https://remote.example/p/1') . '","type":"Like"}', $row['payload_raw']);
    }

    /** 3c the decoded document matches */
    public function test_outbound_payload_decoded_document_matches(): void
    {
        $m = self::outboundEnv();
        $row = self::runP(OutboundGetPayload::class, $m, ['id' => 1])['object'];
        $likeDoc = '{"@context":["https://www.w3.org/ns/activitystreams"],"id":"https://social.mysite.tld/activitypub/users/site-admin#likes/' . md5('https://remote.example/p/1') . '","type":"Like"}';
        self::assertSame(json_decode($likeDoc, true), $row['payload_json']);
    }

    /** 3d the metadata round-trips */
    public function test_outbound_payload_metadata_round_trips(): void
    {
        $m = self::outboundEnv();
        $row = self::runP(OutboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertSame([1, 'Like', 'https://remote.example/p/1', 300], [$row['id'], $row['type'], $row['object'], $row['createdon']]);
    }

    /** 3e the raw column stays off the row */
    public function test_outbound_payload_raw_column_stays_off_the_row(): void
    {
        $m = self::outboundEnv();
        $row = self::runP(OutboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertFalse(isset($row['payload']));
    }

    /** 3f the joined actor identity is not exposed */
    public function test_outbound_payload_joined_actor_identity_not_exposed(): void
    {
        $m = self::outboundEnv();
        $row = self::runP(OutboundGetPayload::class, $m, ['id' => 1])['object'];
        self::assertFalse(isset($row['actor_privatekey']));
    }

    /** 3g an empty payload fails gracefully */
    public function test_outbound_empty_payload_fails_gracefully(): void
    {
        $m = self::outboundEnv();
        $response = self::runP(OutboundGetPayload::class, $m, ['id' => 2]);
        self::assertFalse($response['success']);
    }

    /** 3h with the new lexicon key */
    public function test_outbound_empty_payload_lexicon_key(): void
    {
        $m = self::outboundEnv();
        $response = self::runP(OutboundGetPayload::class, $m, ['id' => 2]);
        self::assertSame('activitypub.remote_err_payload_missing', $response['message']);
    }

    // --- 4. the activity payload reader equals the public pipeline ------------

    private static function publishedPostEnv(): array
    {
        $m = self::env();
        $m->config['site_url'] = 'https://social.mysite.tld/';
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'privatekey' => 'PRIVKEY-1']);
        $tombstone = self::addActivity($m, ['actor' => 1, 'resource' => 0, 'action' => 'Update', 'type' => 'Note', 'to' => null, 'cc' => null, 'createdon' => 100]);
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home', 'description' => 'About', 'content' => 'CONTENT', 'published' => 1, 'deleted' => 0, 'publishedon' => 100, 'editedon' => 300]);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'resource' => 42, 'target' => self::OWNER . '/posts/1', 'createdon' => 400]);
        $create = self::addActivity($m, ['actor' => 1, 'resource' => 42, 'action' => 'Create', 'type' => 'Note', 'to' => null, 'cc' => null, 'createdon' => 100]);
        $update = self::addActivity($m, ['actor' => 1, 'resource' => 42, 'action' => 'Update', 'type' => 'Note', 'to' => null, 'cc' => null, 'createdon' => 200]);
        return [$m, $tombstone, $create, $update];
    }

    /** 4a the read succeeds */
    public function test_activity_payload_tombstone_read_succeeds(): void
    {
        [, $tombstone] = self::publishedPostEnv();
        $response = self::runP(ActivityGetPayload::class, self::$modx, ['id' => $tombstone->get('id')]);
        self::assertTrue(is_array($response) && $response['success']);
    }

    /** 4b the payload is the public builder output */
    public function test_activity_payload_tombstone_is_the_builder_output(): void
    {
        [$m, $tombstone] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $tombstone->get('id')])['object']['payload'] ?? null;
        self::assertSame((new ActivityBuilder($m))->buildActivity($tombstone, self::OWNER), $doc);
    }

    /** 4c the activity id is the row permalink */
    public function test_activity_payload_tombstone_id_is_the_row_permalink(): void
    {
        [$m, $tombstone] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $tombstone->get('id')])['object']['payload'];
        self::assertSame(self::OWNER . '/posts/' . $tombstone->get('id') . '/activity', $doc['id']);
    }

    /** 4d the actor is the owner uri */
    public function test_activity_payload_tombstone_actor_is_the_owner_uri(): void
    {
        [$m, $tombstone] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $tombstone->get('id')])['object']['payload'];
        self::assertSame(self::OWNER, $doc['actor']);
    }

    /** 4e the type is the action */
    public function test_activity_payload_tombstone_type_is_the_action(): void
    {
        [$m, $tombstone] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $tombstone->get('id')])['object']['payload'];
        self::assertSame('Update', $doc['type']);
    }

    /** 4f the published post is the public builder output */
    public function test_activity_payload_published_is_the_builder_output(): void
    {
        [$m, , , $update] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $update->get('id')])['object']['payload'] ?? null;
        self::assertSame((new ActivityBuilder($m))->buildActivity($update, self::OWNER), $doc);
    }

    /** 4g the object carries the canonical publication id */
    public function test_activity_payload_published_carries_the_canonical_publication_id(): void
    {
        [$m, , $create, $update] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $update->get('id')])['object']['payload'];
        self::assertSame(self::OWNER . '/posts/' . $create->get('id'), $doc['object']['id']);
    }

    /** 4h the rendered content is served */
    public function test_activity_payload_published_rendered_content_is_served(): void
    {
        [$m, , , $update] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $update->get('id')])['object']['payload'];
        self::assertSame('CONTENT-42', $doc['object']['content']);
    }

    /** 4i the like count comes from the stored inbounds */
    public function test_activity_payload_published_like_count_from_the_stored_inbounds(): void
    {
        [$m, , , $update] = self::publishedPostEnv();
        $doc = self::runP(ActivityGetPayload::class, $m, ['id' => $update->get('id')])['object']['payload'];
        self::assertSame(1, $doc['object']['likes']['totalItems']);
    }

    /** 4j the response metadata */
    public function test_activity_payload_response_metadata(): void
    {
        [$m, , , $update] = self::publishedPostEnv();
        $object = self::runP(ActivityGetPayload::class, $m, ['id' => $update->get('id')])['object'];
        self::assertSame(
            [$update->get('id'), 'Update', 'Note', 42, 'Home'],
            [$object['id'], $object['action'], $object['type'], $object['resource'], $object['resource_pagetitle']],
        );
    }

    /** 4k a missing actor fails gracefully */
    public function test_activity_payload_missing_actor_fails_gracefully(): void
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $orphan = self::addActivity($m, ['actor' => 999, 'resource' => 0, 'createdon' => 10]);
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => $orphan->get('id')]);
        self::assertFalse($response['success']);
    }

    /** 4l with the new lexicon key */
    public function test_activity_payload_missing_actor_lexicon_key(): void
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $orphan = self::addActivity($m, ['actor' => 999, 'resource' => 0, 'createdon' => 10]);
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => $orphan->get('id')]);
        self::assertSame('activitypub.activity_err_actor_missing', $response['message']);
    }

    /** 4m a missing service fails gracefully */
    public function test_activity_payload_missing_service_fails_gracefully(): void
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $row = self::addActivity($m, ['actor' => 1, 'resource' => 0, 'createdon' => 10]);
        $m->services->items = [];
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => $row->get('id')]);
        self::assertFalse($response['success']);
    }

    /** 4n with the tables-not-ready key */
    public function test_activity_payload_missing_service_tables_not_ready_key(): void
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $row = self::addActivity($m, ['actor' => 1, 'resource' => 0, 'createdon' => 10]);
        $m->services->items = [];
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => $row->get('id')]);
        self::assertSame('activitypub.remote_err_not_ready', $response['message']);
    }

    // --- 5. the login gate -----------------------------------------------------

    /** 5a the inbound reader is anonymous-blocked */
    public function test_inbound_reader_is_anonymous_blocked(): void
    {
        $m = self::env();
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 1]);
        self::assertSame([false, 'permission_denied_processor'], [$response['success'], $response['message']]);
    }

    /** 5b the activity reader is anonymous-blocked */
    public function test_activity_reader_is_anonymous_blocked(): void
    {
        $m = self::env();
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => 1]);
        self::assertSame([false, 'permission_denied_processor'], [$response['success'], $response['message']]);
    }

    /** 5c the outbound reader is anonymous-blocked */
    public function test_outbound_reader_is_anonymous_blocked(): void
    {
        $m = self::env();
        $response = self::runP(OutboundGetPayload::class, $m, ['id' => 1]);
        self::assertSame([false, 'permission_denied_processor'], [$response['success'], $response['message']]);
    }

    // --- 6. clean failures on missing ids ---------------------------------------

    /** 6a inbound without an id */
    public function test_inbound_without_an_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(InboundGetPayload::class, $m, []);
        self::assertSame([false, 'activitypub.inbound_err_ns'], [$response['success'], $response['message']]);
    }

    /** 6b inbound unknown id */
    public function test_inbound_unknown_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(InboundGetPayload::class, $m, ['id' => 404]);
        self::assertSame([false, 'activitypub.inbound_err_nfs'], [$response['success'], $response['message']]);
    }

    /** 6c activity without an id */
    public function test_activity_without_an_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(ActivityGetPayload::class, $m, []);
        self::assertSame([false, 'activitypub.activity_err_ns'], [$response['success'], $response['message']]);
    }

    /** 6d activity unknown id */
    public function test_activity_unknown_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(ActivityGetPayload::class, $m, ['id' => 404]);
        self::assertSame([false, 'activitypub.activity_err_nfs'], [$response['success'], $response['message']]);
    }

    /** 6e outbound without an id */
    public function test_outbound_without_an_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(OutboundGetPayload::class, $m, []);
        self::assertSame([false, 'activitypub.remote_err_ns'], [$response['success'], $response['message']]);
    }

    /** 6f outbound unknown id */
    public function test_outbound_unknown_id(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(OutboundGetPayload::class, $m, ['id' => 404]);
        self::assertSame([false, 'activitypub.remote_err_nfs'], [$response['success'], $response['message']]);
    }

    // --- 7. the grids stay redacted ----------------------------------------------

    private static function redactionEnv(): ConditionModx
    {
        $m = self::env();
        self::login($m);
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'privatekey' => 'PRIVKEY-1']);
        self::addResource($m, ['id' => 42, 'pagetitle' => 'Home']);
        self::addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'target' => 'https://social.mysite.tld/posts/42', 'resource' => 42, 'payload' => '{"type":"Like"}', 'createdon' => 100]);
        self::addActivity($m, ['actor' => 1, 'resource' => 42, 'createdon' => 10]);
        self::addOutbound($m, ['actor' => 1, 'type' => 'Like', 'object' => 'https://remote.example/p/1', 'payload' => '{"type":"Like"}', 'createdon' => 300]);
        return $m;
    }

    /** 7a the inbound grid drops the payload */
    public function test_the_inbound_grid_drops_the_payload(): void
    {
        $m = self::redactionEnv();
        $body = self::runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame([false], array_map(fn ($r) => isset($r['payload']), $body['results']));
    }

    /** 7b the activity grid drops the private key */
    public function test_the_activity_grid_drops_the_private_key(): void
    {
        $m = self::redactionEnv();
        $body = self::runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame([false], array_map(fn ($r) => isset($r['actor_privatekey']), $body['results']));
    }

    /** 7b2 the activity grid keeps the soft-delete marker */
    public function test_the_activity_grid_keeps_the_soft_delete_marker(): void
    {
        $m = self::redactionEnv();
        $m->actors[0]->set('deletedon', 123);
        $body = self::runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);

        self::assertSame([false], array_map(fn ($r) => isset($r['actor_privatekey']), $body['results']));
        self::assertSame([123], array_map(fn ($r) => $r['actor_deletedon'] ?? null, $body['results']));
    }

    /** 7c the remote grid drops the payload */
    public function test_the_remote_grid_drops_the_payload(): void
    {
        $m = self::redactionEnv();
        $body = self::runList(OutboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame([false], array_map(fn ($r) => isset($r['payload']), $body['results']));
    }

    /** 7d the remote grid drops the joined key material */
    public function test_the_remote_grid_drops_the_joined_key_material(): void
    {
        $m = self::redactionEnv();
        $body = self::runList(OutboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame([false], array_map(fn ($r) => isset($r['actor_privatekey']), $body['results']));
    }

    /** 7e the remote grid keeps the actor name */
    public function test_the_remote_grid_keeps_the_actor_name(): void
    {
        $m = self::redactionEnv();
        $body = self::runList(OutboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('site-admin', $body['results'][0]['actorname']);
    }

    // --- 8. the wiring of the manager ui -----------------------------------------

    /** @return array<string, string> the lexicon keys of default.inc.php */
    private static function lexicon(): array
    {
        $lexiconFile = __DIR__ . '/../../../lexicon/en/default.inc.php';
        return (static function () use ($lexiconFile): array {
            require $lexiconFile;
            return $_lang;
        })();
    }

    /** 8 the payload lexicon keys exist */
    public static function payloadLexiconKeysProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.payload.title', 'activitypub.payload.copy', 'activitypub.payload.copied',
            'activitypub.payload.loading', 'activitypub.payload.err', 'activitypub.payload.not_json',
            'activitypub.inbound.view_payload', 'activitypub.inbound.payload_title', 'activitypub.inbound.payload_note',
            'activitypub.inbound_err_payload_missing', 'activitypub.activity_err_actor_missing',
            'activitypub.activity.view_payload', 'activitypub.activity.payload_title', 'activitypub.activity.payload_note',
            'activitypub.remote.view_payload', 'activitypub.remote.payload_title', 'activitypub.remote.payload_note',
            'activitypub.remote_err_payload_missing',
            'activitypub.inbound_err_ns', 'activitypub.inbound_err_nfs', 'activitypub.activity_err_ns',
            'activitypub.activity_err_nfs', 'activitypub.remote_err_ns', 'activitypub.remote_err_nfs',
            'activitypub.field.actor', 'activitypub.field.type', 'activitypub.field.createdon',
            'activitypub.field.pagetitle', 'activitypub.field.object', 'activitypub.field.remoteactor',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('payloadLexiconKeysProvider')]
    public function test_payload_lexicon_key_exists(string $key): void
    {
        self::assertArrayHasKey($key, self::lexicon());
    }

    /** 8 the payload window exists next to the widgets */
    public function test_the_payload_window_exists(): void
    {
        self::assertFileExists($this->repoRoot() . '/assets/components/activitypub/js/mgr/widgets/payload/window.js');
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    private static function homeFile(): string
    {
        return file_get_contents(__DIR__ . '/../../../src/Controllers/Home.php');
    }

    /** 8 the window loads after the remote grid */
    public function test_the_window_loads_after_the_remote_grid(): void
    {
        $home = self::homeFile();
        $windowPos = strpos($home, 'mgr/widgets/payload/window.js');
        $gridPos = strpos($home, 'mgr/widgets/remote/grid.js');
        self::assertTrue($windowPos !== false && $gridPos !== false && $windowPos > $gridPos);
    }

    /** 8 the window loads before the home panel */
    public function test_the_window_loads_before_the_home_panel(): void
    {
        $home = self::homeFile();
        $windowPos = strpos($home, 'mgr/widgets/payload/window.js');
        $panelPos = strpos($home, 'mgr/widgets/home/panel.js');
        self::assertTrue($windowPos !== false && $panelPos !== false && $windowPos < $panelPos);
    }

    /** 8 the grids wire the menu item */
    public static function payloadGridsProvider(): array
    {
        $root = dirname(__DIR__, 6) . '/assets/components/activitypub/js/mgr/widgets';
        return [
            [$root . '/inbound/grid.js', 'Inbound\\\\GetPayload'],
            [$root . '/activity/grid.js', 'Activity\\\\GetPayload'],
            [$root . '/remote/grid.js', 'Outbound\\\\GetPayload'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('payloadGridsProvider')]
    public function test_the_grid_wires_the_menu_item(string $file, string $action): void
    {
        $js = file_get_contents($file);
        self::assertTrue(str_contains($js, $action) && str_contains($js, 'viewPayload'), $file);
    }

    /** 8 the window encodes the payload text */
    public function test_the_window_encodes_the_payload_text(): void
    {
        $window = file_get_contents($this->repoRoot() . '/assets/components/activitypub/js/mgr/widgets/payload/window.js');
        self::assertStringContainsString('htmlEncode', $window);
    }

    /** 8 the window has a no-op submit */
    public function test_the_window_has_a_no_op_submit(): void
    {
        $window = file_get_contents($this->repoRoot() . '/assets/components/activitypub/js/mgr/widgets/payload/window.js');
        self::assertTrue(str_contains($window, 'submit: function () {') && str_contains($window, 'return false;'));
    }
}
