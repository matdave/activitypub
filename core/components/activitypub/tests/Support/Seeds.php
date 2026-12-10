<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;

/**
 * The parameterized seeds of the suite, written against the diverging
 * makeEnv/makeActor/makeLogin/add*Row copies of the harnesses.
 *
 * Parameters the harness families diverged on, and where they live now:
 * - site_url / config map        -> FakeModx::__construct(config);
 * - site user existence          -> $modx->users (plain rows, count only);
 * - manuallyApprovesFollowers    -> Seeds::actor(..., $manual);
 * - remote actor document shape  -> Seeds::remoteActorDoc($uri, $inbox,
 *                                   $publicKeyPem, $sharedInbox);
 * - the pinned resource render   -> FakeActivity::$pinnedContent /
 *                                   FakeResource::parseContent().
 */
final class Seeds
{
    /** The fake install of every harness: never a placeholder host. */
    public const SITE_URL = 'https://social.mysite.tld/';

    public static function modx(array $config = []): FakeModx
    {
        return new FakeModx($config + ['site_url' => self::SITE_URL]);
    }

    /** A stored actor with real keys; $manual is manuallyApprovesFollowers. */
    public static function actor(FakeModx $modx, array $keys, string $username, int $id = 1, int $manual = 0): FakeActor
    {
        $actor = new FakeActor([
            'id' => $id,
            'username' => $username,
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
            'manuallyApprovesFollowers' => $manual,
        ]);
        $actor->modx = $modx;
        return $actor;
    }

    /** A manager user row for the login gates of the real processors. */
    public static function user(int $id, string $username): FakeUser
    {
        return new FakeUser(['id' => $id, 'username' => $username]);
    }

    /** A resource row with the publishable defaults of the old harnesses. */
    public static function resource(array $data = []): FakeResource
    {
        return new FakeResource($data + ['id' => 42, 'createdby' => 2, 'published' => 1, 'deleted' => 0]);
    }

    /** Store a resource row; $keyById mirrors the outbox-family stores. */
    public static function addResourceRow(FakeModx $modx, int $id, array $data = [], bool $keyById = true): FakeResource
    {
        $row = self::resource($data + ['id' => $id]);
        if ($keyById) {
            $modx->resources[$id] = $row;
        } else {
            $modx->resources[] = $row;
        }
        return $row;
    }

    /**
     * The remote actor document a remote server serves: id, type, inbox and
     * the publicKey the fetchKey path resolves. $sharedInbox adds the
     * endpoints.sharedInbox the delivery prefers.
     */
    public static function remoteActorDoc(string $uri, string $inbox, ?string $publicKeyPem = null, ?string $sharedInbox = null): array
    {
        $doc = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $uri,
            'type' => 'Person',
            'inbox' => $inbox,
        ];
        if ($sharedInbox !== null) {
            $doc['endpoints'] = ['sharedInbox' => $sharedInbox];
        }
        if ($publicKeyPem !== null) {
            $doc['publicKey'] = ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => $publicKeyPem];
        }
        return $doc;
    }

    /** The exact Accept shape the inbox auto-accept and the grid approval both send. */
    public static function expectedAccept(string $followerUri, string $owner): array
    {
        return [
            '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
            'id' => $owner . '#accepts/followers/' . md5($followerUri),
            'type' => 'Accept',
            'actor' => $owner,
            'object' => ['type' => 'Follow', 'actor' => $followerUri, 'object' => $owner],
            'to' => [$followerUri],
        ];
    }

    /** The exact Undo(Follow) an unapproval sends so the remote stops following. */
    public static function expectedUndo(string $followerUri, string $owner): array
    {
        return [
            '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
            'id' => $owner . '#undos/followers/' . md5($followerUri),
            'type' => 'Undo',
            'actor' => $owner,
            'object' => ['type' => 'Follow', 'actor' => $followerUri, 'object' => $owner],
            'to' => [$followerUri],
        ];
    }

    /** The Follow activity a remote follower sends to an inbox. */
    public static function followActivity(string $actorUri, string $objectUri): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $actorUri . '#follows/1',
            'type' => 'Follow',
            'actor' => $actorUri,
            'object' => $objectUri,
        ];
    }
}
