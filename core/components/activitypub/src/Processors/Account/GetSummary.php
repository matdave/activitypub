<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\AccountState;
use MatDave\ActivityPub\Utils\Notifications;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;

/**
 * The counts behind the notification box, read from ap_notification grouped
 * by type. Disabled types still have their rows recorded; the summary zeroes
 * only the visible count while keeping the raw total. Pending follows stay a
 * separate follower-row count and are not affected by marking notifications
 * read. The actor block carries the raw editable profile fields so the page
 * can render the profile form without URL rewriting or private data.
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
        $summary['actor'] = self::actorSummary($modx, $actor);

        $raw = (new Notifications($modx))->counts($actorId);
        $pending = (int)$modx->getCount(Follower::class, ['actor' => $actorId, 'approved' => 0]);
        $summary['raw'] = $raw;
        $summary['pending_followers'] = $pending;

        foreach (AccountState::TYPES as $type) {
            $summary['counts'][$type] = $prefs['types'][$type] ? $raw[$type] : 0;
        }

        return $summary;
    }

    /**
     * The public actor summary shared by the page config and the profile save
     * response. Only the whitelisted fields are returned, from the raw row so
     * profile and icon stay in their stored form for editing.
     *
     * @return array{id: int, username: string, uri: string, deleted: bool, type: string, fullname: string, profile: string, icon: string, manuallyApprovesFollowers: bool}
     */
    public static function actorSummary(modX $modx, Actor $actor): array
    {
        $raw = $actor->toArray('', true);
        $username = (string)$actor->get('username');

        return [
            'id' => (int)$actor->get('id'),
            'username' => $username,
            'uri' => Service::ownerUriFor($modx, $username),
            'deleted' => $actor->isDeleted(),
            'type' => (string)($raw['type'] ?? ''),
            'fullname' => (string)($raw['fullname'] ?? ''),
            'profile' => (string)($raw['profile'] ?? ''),
            'icon' => (string)($raw['icon'] ?? ''),
            'manuallyApprovesFollowers' => (bool)($raw['manuallyApprovesFollowers'] ?? false),
        ];
    }
}
