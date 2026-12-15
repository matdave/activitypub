<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\AccountPosts;
use MatDave\ActivityPub\Utils\AccountState;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;

/**
 * The counts behind the review box. Like, share and reply rows are stored in
 * ap_inbound and scoped by the actor's posts (AccountPosts). Replies are
 * counted by resource only: target is the reply's own URI, never the post it
 * answers. Pending follows are the reviewable set and never age out by
 * last-seen.
 */
class GetSummary extends Base
{
    public function process()
    {
        return $this->success('', self::build($this->modx, $this->actor(), $this->userId()));
    }

    /**
     * The summary of one actor, shared by the processor and the page
     * controller so the first render needs no second request.
     *
     * @return array<string, mixed>
     */
    public static function build(modX $modx, ?Actor $actor, int $userId): array
    {
        $prefs = (new AccountState($modx))->load($userId);

        $summary = [
            'actor' => null,
            'counts' => array_fill_keys(AccountState::TYPES, 0),
            'raw' => array_fill_keys(AccountState::TYPES, 0),
            'enabled' => $prefs['types'],
            'pending_followers' => 0,
            'prefs' => $prefs,
            'can_create_actor' => Permissions::has($modx, Permissions::ACTOR_CREATE),
        ];
        if ($actor === null) {
            return $summary;
        }

        $actorId = (int)$actor->get('id');
        $username = (string)$actor->get('username');
        $summary['actor'] = [
            'id' => $actorId,
            'username' => $username,
            'uri' => Service::ownerUriFor($modx, $username),
            'deleted' => $actor->isDeleted(),
        ];

        [$resourceIds, $targetUris, $statusIds] = (new AccountPosts($modx))->scopes($actorId, $username);
        [$raw, $new] = self::inboundCounts($modx, $resourceIds, $targetUris, $statusIds, $prefs['seen']);

        $pending = (int)$modx->getCount(Follower::class, ['actor' => $actorId, 'approved' => 0]);
        $raw['follow'] = $pending;
        $new['follow'] = $pending;
        $summary['raw'] = $raw;
        $summary['pending_followers'] = $pending;

        foreach (AccountState::TYPES as $type) {
            $summary['counts'][$type] = $prefs['types'][$type] ? $new[$type] : 0;
        }

        return $summary;
    }

    /**
     * One pass over the inbound rows of the actor's posts: the raw totals and
     * the totals newer than each type's last-seen timestamp.
     *
     * @param int[] $resourceIds
     * @param string[] $targetUris
     * @param int[] $statusIds
     * @param array<string, int> $seen
     * @return array{0: array<string,int>, 1: array<string,int>}
     */
    private static function inboundCounts(modX $modx, array $resourceIds, array $targetUris, array $statusIds, array $seen): array
    {
        $raw = ['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0];
        $new = ['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0];
        if ($resourceIds === [] && $targetUris === [] && $statusIds === []) {
            return [$raw, $new];
        }

        $conditions = ['type:IN' => ['Create', 'Like', 'Announce']];
        $target = [];
        if ($resourceIds !== []) {
            $target['resource:IN'] = $resourceIds;
        }
        if ($statusIds !== []) {
            $target[array_key_exists('resource:IN', $target) ? 'OR:status:IN' : 'status:IN'] = $statusIds;
        }
        if ($targetUris !== []) {
            $target[array_key_exists('resource:IN', $target) || array_key_exists('status:IN', $target) ? 'OR:target:IN' : 'target:IN'] = $targetUris;
        }
        if ($target !== []) {
            $conditions[] = $target;
        }

        $c = $modx->newQuery(Inbound::class);
        $c->where($conditions, 'AND');
        foreach ($modx->getCollection(Inbound::class, $c) as $row) {
            if (!AccountPosts::ownsInbound($row, $resourceIds, $targetUris, $statusIds)) {
                continue;
            }
            $key = match ((string)$row->get('type')) {
                'Create' => 'reply',
                'Like' => 'like',
                'Announce' => 'share',
            };
            $raw[$key]++;
            // a zero last-seen means "never seen": the whole history is new
            $lastSeen = (int)($seen[$key] ?? 0);
            if ($lastSeen <= 0 || (int)$row->get('createdon') > $lastSeen) {
                $new[$key]++;
            }
        }

        return [$raw, $new];
    }
}
