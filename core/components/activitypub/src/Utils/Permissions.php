<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Actor;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modUserGroupMember;
use MODX\Revolution\modX;
use Throwable;

/**
 * The permission names of the extra: the manager page gate, the self-service
 * account gate and one permission per manager action. The installer, the
 * controllers and the processors all read this class, so the declared names
 * cannot drift from the gates that enforce them.
 */
final class Permissions
{
    public const ADMIN = 'activitypub_admin';
    public const ACCOUNT = 'activitypub_account';
    public const ACTOR_CREATE = 'activitypub_actor_create';
    public const ACTOR_EDIT = 'activitypub_actor_edit';
    public const ACTOR_DELETE = 'activitypub_actor_delete';
    public const VIEW_FOLLOWERS = 'activitypub_view_followers';
    public const AUTHORIZE_FOLLOWERS = 'activitypub_authorize_followers';
    public const REMOVE_FOLLOWERS = 'activitypub_remove_followers';
    public const VIEW_INBOUND = 'activitypub_view_inbound';
    public const MODERATE_INBOUND = 'activitypub_moderate_inbound';
    public const VIEW_ACTIVITY = 'activitypub_view_activity';
    public const MODERATE_OUTBOUND = 'activitypub_moderate_outbound';
    public const VIEW_OUTBOUND = 'activitypub_view_outbound';
    public const PUBLISH = 'activitypub_publish';

    /** The self-service group the installer provisions and actor owners join */
    public const USER_GROUP = 'ActivityPub User';

    /**
     * The permission names with their plain-text descriptions. Plain text
     * avoids a lexicon entry: the AdministratorTemplate's lexicon topic is
     * the core `permissions` topic, where the extra's keys do not exist.
     *
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        return [
            self::ADMIN => 'Access the ActivityPub manager page and all of its tabs',
            self::ACCOUNT => 'Access the self-service My ActivityPub account page',
            self::ACTOR_CREATE => 'Create an ActivityPub actor',
            self::ACTOR_EDIT => 'Edit an ActivityPub actor',
            self::ACTOR_DELETE => 'Delete an ActivityPub actor',
            self::VIEW_FOLLOWERS => 'View the followers of an ActivityPub actor',
            self::AUTHORIZE_FOLLOWERS => 'Approve or unapprove followers of an ActivityPub actor',
            self::REMOVE_FOLLOWERS => 'Remove followers of an ActivityPub actor',
            self::VIEW_INBOUND => 'View received ActivityPub activities and their payloads',
            self::MODERATE_INBOUND => 'Remove received ActivityPub activities',
            self::VIEW_ACTIVITY => 'View and remove the local ActivityPub outbox history',
            self::MODERATE_OUTBOUND => 'Approve or reject local posts held by outbound approval',
            self::VIEW_OUTBOUND => 'View and remove the stored outbound ActivityPub interactions',
            self::PUBLISH => 'Like, boost and undo outbound ActivityPub interactions',
        ];
    }

    /**
     * Every permission name, in declaration order.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::descriptions());
    }

    public static function has(modX $modx, string $permission): bool
    {
        return (bool)$modx->hasPermission($permission);
    }

    /**
     * The actor of the logged-in user, or null. The actor/user relation is
     * strictly one-to-one (ap_actor.user is unique), so there is no ambiguity
     * about which actor a self-service request owns.
     */
    public static function accountActor(modX $modx): ?Actor
    {
        $userId = (int)($modx->user?->get('id') ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $actor = $modx->getObject(Actor::class, ['user' => $userId]);

        return $actor instanceof Actor ? $actor : null;
    }

    public static function accountActorId(modX $modx): ?int
    {
        $actor = self::accountActor($modx);

        return $actor === null ? null : (int)$actor->get('id');
    }

    public static function ownsActor(modX $modx, int $actorId): bool
    {
        if ($actorId <= 0) {
            return false;
        }
        $actor = self::accountActor($modx);

        return $actor !== null && (int)$actor->get('id') === $actorId;
    }

    /**
     * The "own" mode of the outbound (Remote) processors, sent by the My
     * ActivityPub page: null when the request does not ask for it, otherwise
     * the caller's own actor id (0 when the caller has no actor, so nothing
     * matches). In own mode the request can never name another actor.
     */
    public static function ownOutboundScope(modX $modx, mixed $own): ?int
    {
        if (!filter_var($own, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return self::accountActorId($modx) ?? 0;
    }

    /**
     * The scope a self-service caller is forced to: null when $permission
     * grants full visibility, otherwise the caller's own actor id (0 when the
     * caller has no actor, so the scope matches nothing). A caller that holds
     * only activitypub_account can never widen this from the request.
     */
    public static function accountScope(modX $modx, string $permission): ?int
    {
        if (self::has($modx, $permission)) {
            return null;
        }
        if (!self::has($modx, self::ACCOUNT)) {
            // the gate denies these callers before they reach a query
            return 0;
        }

        return self::accountActorId($modx) ?? 0;
    }

    /**
     * Add or remove one actor owner in the self-service group. The group name
     * is the same constant the installer provisions, so runtime membership and
     * the install sync cannot drift. Actor lifecycle callers treat a false
     * return as a logged warning, never as a failed actor action.
     */
    public static function syncActorMembership(modX $modx, int $userId, bool $member = true): bool
    {
        if ($userId <= 0) {
            return true;
        }
        try {
            $group = $modx->getObject(modUserGroup::class, ['name' => self::USER_GROUP]);
            if (!$group) {
                $modx->log(
                    modX::LOG_LEVEL_WARN,
                    'ActivityPub: the ' . self::USER_GROUP . ' group is missing, the membership of user ' . $userId . ' was not ' . ($member ? 'created' : 'removed') . '.'
                );
                return false;
            }

            $groupId = (int)$group->get('id');
            if (!$member) {
                return self::removeMember($modx, $groupId, $userId);
            }

            if ($modx->getObject(modUserGroupMember::class, ['user_group' => $groupId, 'member' => $userId])) {
                return true;
            }

            $row = $modx->newObject(modUserGroupMember::class);
            if (!$row) {
                $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to create the membership of user ' . $userId . '.');
                return false;
            }
            $row->set('user_group', $groupId);
            $row->set('member', $userId);
            $row->set('role', 1);
            $row->set('rank', 0);
            if (!$row->save()) {
                $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to save the membership of user ' . $userId . '.');
                return false;
            }
            self::flushPermissions($modx);
            return true;
        } catch (Throwable $e) {
            $modx->log(
                modX::LOG_LEVEL_WARN,
                'ActivityPub: the membership of user ' . $userId . ' could not be ' . ($member ? 'created' : 'removed') . ': ' . $e->getMessage()
            );
            return false;
        }
    }

    private static function removeMember(modX $modx, int $groupId, int $userId): bool
    {
        $removed = 0;
        $failed = false;
        foreach ($modx->getIterator(modUserGroupMember::class, ['user_group' => $groupId, 'member' => $userId]) as $row) {
            if ($row->remove()) {
                $removed++;
                continue;
            }
            $failed = true;
            $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to remove the membership of user ' . $userId . '.');
        }
        if ($removed > 0) {
            self::flushPermissions($modx);
        }
        return !$failed;
    }

    private static function flushPermissions(modX $modx): void
    {
        $modx->cacheManager?->flushPermissions();
    }

    /** The uniform message of an ownership refusal. */
    public static function denied(modX $modx): string
    {
        return (string)$modx->lexicon('permission_denied_processor');
    }
}
