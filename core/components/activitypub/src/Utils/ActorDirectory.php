<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ActorAlias;
use MODX\Revolution\modX;
use Throwable;

/**
 * The one username directory of the extra: the current usernames of ap_actor
 * plus the retired ones of ap_actor_alias.
 *
 * Every request path that turns a name (a route alias, an owner URI, an
 * @mention, a WebFinger acct) back into an actor goes through forUsername(),
 * so a renamed actor stays reachable under every name it ever used. Matching
 * is case-insensitive in both directions because MySQL compares both username
 * columns under the database's (case-insensitive) collation: a lookup is one
 * indexed read per table, never a walk of the actor table. Unknown names
 * arrive unauthenticated on public routes, so a PHP fallback scan would be a
 * denial-of-service lever.
 *
 * The alias table arrives with the 0.14.0 upgrade; aliasesReady() is the
 * pre-upgrade probe, so a request before the resolver ran simply sees the
 * current names and never touches a missing table.
 */
class ActorDirectory
{
    private modX $modx;

    private ?bool $aliasesReady = null;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * The actor whose current or retired username matches $username, or null.
     * The current names win: a retired name can never shadow a live one, even
     * if a row slipped past uniqueUsername().
     */
    public function forUsername(string $username): ?Actor
    {
        $username = trim($username);
        if ($username === '') {
            return null;
        }
        return $this->current($username) ?? $this->aliasOwner($username);
    }

    /**
     * The actor that currently uses $username (no alias fallback). One
     * indexed read; MySQL's collation makes it case-insensitive.
     */
    public function current(string $username): ?Actor
    {
        $actor = $this->modx->getObject(Actor::class, ['username' => $username]);
        return $actor instanceof Actor ? $actor : null;
    }

    /**
     * The actor a retired username belonged to, or null. This is the only
     * reader of ap_actor_alias that resolves a name to an actor.
     */
    public function aliasOwner(string $username): ?Actor
    {
        $alias = $this->alias($username);
        if (!$alias instanceof ActorAlias) {
            return null;
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => (int)$alias->get('actor')]);
        return $actor instanceof Actor ? $actor : null;
    }

    /**
     * The alias row of a retired username, or null. One indexed read.
     */
    public function alias(string $username): ?ActorAlias
    {
        if (!$this->aliasesReady()) {
            return null;
        }
        $alias = $this->modx->getObject(ActorAlias::class, ['username' => $username]);
        return $alias instanceof ActorAlias ? $alias : null;
    }

    /**
     * The alias row of $username when $actorId owns it, else null. The rename
     * uses it to reclaim (and delete) one of the actor's own retired names.
     */
    public function aliasOwnedBy(string $username, int $actorId): ?ActorAlias
    {
        $alias = $this->alias($username);
        if ($alias instanceof ActorAlias && (int)$alias->get('actor') === $actorId) {
            return $alias;
        }
        return null;
    }

    /**
     * Is $username claimed by a current actor or a retired one? The
     * anti-impersonation rule of the rename and of uniqueUsername().
     *
     * $exceptActorId exempts the retired names of one actor: reclaiming a
     * username that actor itself retired is not impersonation. Allocation of
     * a new actor passes nothing, so every alias stays reserved.
     */
    public function isTaken(string $username, ?int $exceptActorId = null): bool
    {
        if ($this->current($username) !== null) {
            return true;
        }
        $alias = $this->alias($username);
        if (!$alias instanceof ActorAlias) {
            return false;
        }
        return $exceptActorId === null || (int)$alias->get('actor') !== $exceptActorId;
    }

    /**
     * The retired usernames of an actor, in row order (oldest first). The
     * alsoKnownAs entries of the actor document.
     *
     * @return string[]
     */
    public function aliasesFor(Actor $actor): array
    {
        $actorId = (int)$actor->get('id');
        if ($actorId <= 0 || !$this->aliasesReady()) {
            return [];
        }
        $usernames = [];
        foreach ($this->modx->getIterator(ActorAlias::class, ['actor' => $actorId]) as $alias) {
            if ($alias instanceof ActorAlias && (string)$alias->get('username') !== '') {
                $usernames[] = (string)$alias->get('username');
            }
        }
        return $usernames;
    }

    /**
     * Does the ap_actor_alias table exist? Memoized per instance; any failure
     * reads as "not yet" and is never logged (the pre-upgrade window).
     */
    public function aliasesReady(): bool
    {
        if ($this->aliasesReady !== null) {
            return $this->aliasesReady;
        }
        $this->aliasesReady = false;
        try {
            $pdo = $this->modx->pdo ?? null;
            if (!$pdo) {
                $this->modx->connect();
                $pdo = $this->modx->pdo ?? null;
            }
            if (!$pdo) {
                return false;
            }
            $table = $this->modx->getTableName(ActorAlias::class);
            if (!is_string($table) || $table === '') {
                return false;
            }
            if ($table[0] !== '`') {
                $table = '`' . trim($table, '`') . '`';
            }
            $this->aliasesReady = (bool)@$pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        } catch (Throwable) {
            // fail-safe: an unreadable probe means the table is not there yet
        }
        return $this->aliasesReady;
    }
}
