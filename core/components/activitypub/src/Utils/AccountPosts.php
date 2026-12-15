<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Inbound;
use MODX\Revolution\modX;

/**
 * The posts an actor owns, as the scopes the self-service processors filter
 * by: the local resource ids and status ids of its outbox rows, and the
 * canonical post URIs those targets are served under. The canonical URI is
 * built from the earliest Create row — the id the public outbox serves — with
 * a fallback to the earliest row of a target whose Create is gone.
 */
final class AccountPosts
{
    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /** @return int[] */
    public function resourceIds(int $actorId): array
    {
        return $this->scopes($actorId, '')[0];
    }

    /** @return int[] */
    public function statusIds(int $actorId): array
    {
        return $this->scopes($actorId, '')[2];
    }

    /**
     * @return array{0: int[], 1: string[], 2: int[]} resource ids, canonical post URIs, status ids
     */
    public function scopes(int $actorId, string $username): array
    {
        $resources = [];
        $statuses = [];
        $earliest = [];
        $creates = [];
        foreach ($this->modx->getCollection(Activity::class, ['actor' => $actorId]) as $row) {
            $status = (int)$row->get('status');
            $resource = (int)$row->get('resource');
            if ($status > 0) {
                $key = 's' . $status;
                $statuses[$status] = $status;
            } elseif ($resource > 0) {
                $key = 'r' . $resource;
                $resources[$resource] = $resource;
            } else {
                continue;
            }
            $id = (int)$row->get('id');
            if (!isset($earliest[$key]) || $id < $earliest[$key]) {
                $earliest[$key] = $id;
            }
            if ((string)$row->get('action') === 'Create'
                && (!isset($creates[$key]) || $id < $creates[$key])) {
                $creates[$key] = $id;
            }
        }

        $targets = [];
        if ($username !== '') {
            $owner = \MatDave\ActivityPub\Service::ownerUriFor($this->modx, $username);
            foreach ($earliest as $key => $firstId) {
                $targets[] = ActivityBuilder::postUri($owner, $creates[$key] ?? $firstId);
            }
        }

        return [array_values($resources), $targets, array_values($statuses)];
    }

    /**
     * Is the inbound row about one of the actor's posts? A reply is stored
     * against the resource or status it resolved to; a like or share may only
     * carry the canonical post URI (both target ids are null when the ingest
     * could not resolve a post of ours), so both are checked for those types.
     *
     * @param int[] $resourceIds
     * @param string[] $targetUris
     * @param int[] $statusIds
     */
    public static function ownsInbound(Inbound $row, array $resourceIds, array $targetUris, array $statusIds = []): bool
    {
        $type = (string)$row->get('type');
        $resource = $row->get('resource') === null ? 0 : (int)$row->get('resource');
        $status = $row->get('status') === null ? 0 : (int)$row->get('status');
        $target = (string)$row->get('target');
        $local = in_array($resource, $resourceIds, true) || in_array($status, $statusIds, true);
        $targeted = in_array($target, $targetUris, true);

        return match ($type) {
            'Create' => $local,
            'Like', 'Announce' => $local || $targeted,
            default => false,
        };
    }
}
