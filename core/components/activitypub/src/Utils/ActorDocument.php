<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;

/**
 * The one actor document builder: the endpoint at /users/{username} and the
 * Update{Person} a rename federates serve the same JSON, so a peer that
 * fetched the document and a peer that received the Update cannot disagree.
 *
 * The document is an explicit whitelist: keys are listed in one place, the
 * private key never is, and retired usernames are exposed as alsoKnownAs
 * (never as movedTo — a rename is not a Move: the actor, its followers and
 * its key stay).
 */
class ActorDocument
{
    /**
     * The actor columns the public document exposes. A save that changes any
     * of them earns an Update{Person}; owner reassignment and keys do not.
     */
    public const DOCUMENT_FIELDS = ['type', 'fullname', 'profile', 'icon', 'manuallyApprovesFollowers'];

    private modX $modx;

    private ?ActorDirectory $directory = null;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * The ActivityStreams Person document of a local actor.
     */
    public function build(Actor $actor): array
    {
        $owner = $this->ownerUri($actor);
        $document = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner,
            'type' => $actor->get('type'),
            'following' => $owner . '/following',
            'followers' => $owner . '/followers',
            'inbox' => $owner . '/inbox',
            'outbox' => $owner . '/outbox',
            'preferredUsername' => $actor->get('username'),
            'name' => $actor->get('fullname'),
            'manuallyApprovesFollowers' => (bool)$actor->get('manuallyApprovesFollowers'),
            'published' => date('c', strtotime((string)$actor->get('createdon'))),
            'publicKey' => [
                'id' => $owner . '#main-key',
                'owner' => $owner,
                'publicKeyPem' => $actor->getPublicKey(),
            ],
        ];

        $retired = $this->retiredUris($actor);
        if ($retired !== []) {
            $document['alsoKnownAs'] = $retired;
        }

        $profile = $actor->get('profile');
        if ($profile) {
            $document['url'] = $profile;
        }
        $icon = $actor->get('icon');
        if (!empty($icon)) {
            $document['icon'] = [
                'type' => 'Image',
                'mediaType' => $actor->getIconMime(),
                'url' => $icon,
            ];
        }

        return $document;
    }

    /**
     * The canonical URI of the actor — Service::ownerUriFor(), the one
     * owner-URI formula.
     */
    public function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    /**
     * Whether a save changed one of DOCUMENT_FIELDS between the raw before
     * and after rows; string-compared so int, bool and string forms of the
     * same value are not a change.
     */
    public static function fieldsChanged(array $before, array $after): bool
    {
        foreach (self::DOCUMENT_FIELDS as $field) {
            if ((string)($before[$field] ?? '') !== (string)($after[$field] ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * The URIs of the usernames the actor used before it was renamed.
     *
     * @return string[]
     */
    public function retiredUris(Actor $actor): array
    {
        $uris = [];
        foreach ($this->getDirectory()->aliasesFor($actor) as $username) {
            $uris[] = Service::ownerUriFor($this->modx, $username);
        }
        return $uris;
    }

    private function getDirectory(): ActorDirectory
    {
        return $this->directory ??= new ActorDirectory($this->modx);
    }
}
