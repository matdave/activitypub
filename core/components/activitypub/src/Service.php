<?php

namespace MatDave\ActivityPub;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\MODXPackage\Service as BaseService;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use Throwable;

class Service extends BaseService
{
    public const VERSION = '0.1.0';

    /** Fallback for the activitypub.base_path setting when it is unset or unusable */
    public const DEFAULT_BASE_PATH = '/activitypub';

    public const ATTRIBUTION_SITE = 'site';
    public const ATTRIBUTION_AUTHOR = 'author';
    public const ATTRIBUTION_AUTHOR_WITH_FALLBACK = 'author_with_fallback';

    /** The actor types the manager's create and update processors accept */
    public const ACTOR_TYPES = ['Application', 'Group', 'Organization', 'Person', 'Service'];

    public $namespace = 'activitypub';

    private ?Delivery $delivery = null;

    /** tableExists() results, memoized per service instance (one request) */
    private array $tableProbes = [];

    /**
     * Test seam: inject a Delivery (or null to reset to the lazily created one)
     * so harnesses can run the federation paths without network.
     */
    public function setDelivery(?Delivery $delivery): void
    {
        $this->delivery = $delivery;
    }

    /**
     * Ensure the actor owned by the site user (activitypub.site_user) exists,
     * creating it on first run.
     */
    public function ensureSiteActor(): ?Actor
    {
        $siteUserId = (int)$this->getOption('site_user', [], 1);
        if (!$this->modx->getCount(modUser::class, ['id' => $siteUserId])) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: site user {$siteUserId} from activitypub.site_user does not exist, cannot ensure the site actor.");
            return null;
        }

        $nodeName = (string)$this->getOption('nodeName', [], '');

        return $this->ensureActorForUser($siteUserId, $nodeName, $nodeName);
    }

    /**
     * Ensure an actor exists for a MODX user, creating it on first call.
     */
    public function ensureUserActor(modUser $user): ?Actor
    {
        return $this->ensureActorForUser((int)$user->get('id'), (string)$user->get('username'));
    }

    /**
     * Cheap pre-flight: does the table of an xPDO class exist?
     *
     * The package install's table resolver runs after the bootstrap has already
     * fired ensureSiteActor(), and modX keeps PDO in ERRMODE_SILENT, so the
     * failed queries would only surface as xPDO error log noise on every
     * request. Memoized per service instance (one request), one PDO statement
     * per class, and it never logs: any failure means "not yet".
     */
    public function tableExists(string $className): bool
    {
        if (array_key_exists($className, $this->tableProbes)) {
            return $this->tableProbes[$className];
        }
        $this->tableProbes[$className] = false;
        try {
            $pdo = $this->modx->pdo ?? null;
            if (!$pdo) {
                $this->modx->connect();
                $pdo = $this->modx->pdo ?? null;
            }
            if (!$pdo) {
                return false;
            }
            $table = $this->modx->getTableName($className);
            if (!is_string($table) || $table === '') {
                return false;
            }
            // getTableName() escapes through the platform driver (backticks on
            // MySQL); quote defensively if the driver was never loaded
            if ($table[0] !== '`') {
                $table = '`' . trim($table, '`') . '`';
            }
            // ERRMODE_SILENT (the modX default) makes query() return false on a
            // missing table without logging; @ keeps any driver warning quiet
            $this->tableProbes[$className] = (bool)@$pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        } catch (Throwable) {
            // fail-safe: a failed probe skips the write, it never breaks the request
        }
        return $this->tableProbes[$className];
    }

    /**
     * Do both tables the publish plugin writes to exist? One silent pre-flight
     * so the plugin's activity writes no-op quietly before the tables exist.
     */
    public function tablesReady(): bool
    {
        return $this->tableExists(Actor::class) && $this->tableExists(Activity::class);
    }

    /**
     * Federate a saved activity to its audience's inboxes. Results are keyed
     * per inbox: [url => ['ok' => bool, 'status' => int|null, 'error' => string|null]].
     */
    public function deliverActivity(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        return $this->getDelivery()->deliver($activity, $actor, $activityDoc, $recipients);
    }

    private function getDelivery(): Delivery
    {
        return $this->delivery ??= new Delivery($this->modx);
    }

    /**
     * Federate an Accept(Follow) for a manually approved follower. The original
     * Follow activity is not stored, so it is reconstructed (Mastodon accepts
     * the reconstruction); the id matches the Accept the inbox handler sent for
     * auto-approved follows. Failures are logged and returned, never thrown, so
     * the manager save keeps succeeding.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function acceptFollower(Follower $follower, Actor $actor): array
    {
        $followerUri = (string)$follower->get('user');
        $owner = $this->ownerUri($actor);
        $accept = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#accepts/followers/' . md5($followerUri),
            'type' => 'Accept',
            'actor' => $owner,
            'object' => [
                'type' => 'Follow',
                'actor' => $followerUri,
                'object' => $owner,
            ],
            'to' => [$followerUri],
        ];

        try {
            $remote = $this->getDelivery()->fetchActor($followerUri);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to fetch the remote actor {$followerUri} for the manual approval: " . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => 'fetch failed: ' . $e->getMessage()];
        }
        if ($remote === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$followerUri} could not be fetched for the manual approval, Accept not sent.");
            return ['ok' => false, 'status' => null, 'error' => 'remote actor unfetchable'];
        }
        $inbox = $remote['inbox'] ?? null;
        if (!is_string($inbox) || $inbox === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$followerUri} exposes no inbox, Accept not sent.");
            return ['ok' => false, 'status' => null, 'error' => 'remote actor exposes no inbox'];
        }
        try {
            $result = $this->getDelivery()->deliverToInbox($inbox, $accept, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to send the Accept to {$inbox}: " . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
        }
        if (empty($result['ok'])) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: Accept for {$followerUri} was not accepted by {$inbox}: " . ($result['error'] ?? 'unknown error'));
        }
        return $result;
    }

    /**
     * The local actor URI: site_url + activitypub.base_path + /users/{username}.
     * Keep in sync with base_path_manage in core/components/activitypub/config/settings.php
     * and with the ownerUri() helpers of Delivery and the inbox handlers.
     *
     * The one owner-URI formula of the activity rows: the publish plugin, the
     * backfill engine and the manager share it.
     */
    public function ownerUri(Actor $actor): string
    {
        return rtrim($this->modx->getOption('site_url', null, ''), '/')
            . self::normalizeBasePath($this->getOption('base_path', [], null))
            . '/users/' . $actor->get('username');
    }

    /**
     * The actor that owns the activities of a resource: the site actor, the
     * actor of the resource creator, or that one with a fallback to the site
     * actor. The activitypub.attribution setting decides.
     *
     * The shared resolution of the publish plugin and the backfill engine, so
     * a backfilled post is attributed exactly like a published one.
     *
     * @param int $createdBy the id of the user that created the resource
     */
    public function resolveActor(int $createdBy): ?Actor
    {
        $attribution = $this->getAttribution();
        $author = null;
        if ($attribution !== self::ATTRIBUTION_SITE) {
            // ownership follows the resource creator, not the last editor
            $author = $this->modx->getObject(modUser::class, ['id' => $createdBy]);
        }

        return match ($attribution) {
            self::ATTRIBUTION_SITE => $this->ensureSiteActor(),
            self::ATTRIBUTION_AUTHOR => $author ? $this->ensureUserActor($author) : null,
            self::ATTRIBUTION_AUTHOR_WITH_FALLBACK
                => ($author ? $this->ensureUserActor($author) : null) ?? $this->ensureSiteActor(),
            default => null,
        };
    }

    /**
     * Create and save an ap_activity row for a resource: the one row shape
     * of this extra, shared by the publish plugin and the backfill engine, so
     * a backfilled row and a published one are identical.
     *
     * @param string $action the activity action, e.g. Create
     * @param string $type the object type, e.g. Note
     * @return Activity|null the saved row, null when the save failed
     */
    public function createActivityRow(int $resourceId, Actor $actor, string $action = ActivityBuilder::ACTION_CREATE, string $type = ActivityBuilder::OBJECT_TYPE): ?Activity
    {
        $activity = $this->modx->newObject(Activity::class);
        $activity->set('action', $action);
        $activity->set('type', $type);
        $activity->set('resource', $resourceId);
        $activity->set('actor', $actor->get('id'));
        $activity->set('sensitive', 0);
        $activity->set('public', 1);
        $activity->set('createdon', time());
        $activity->set('to', json_encode([ActivityBuilder::PUBLIC_AUDIENCE]));
        $activity->set('cc', json_encode([$this->ownerUri($actor) . '/followers']));
        if (!$activity->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the ' . $action . ' activity for resource ' . $resourceId . '.');
            return null;
        }

        return $activity;
    }

    /**
     * Federate a saved activity to the audience's inboxes: the shared
     * post-save delivery of the publish plugin and the backfill engine.
     * A delivery failure is logged, it never breaks the caller.
     *
     * @return array [inboxUrl => ['ok' => bool, 'status' => int|null, 'error' => string|null]]
     */
    public function publishActivity(Activity $activity, Actor $actor): array
    {
        try {
            return $this->deliverActivity($activity, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to deliver the ' . $activity->get('action') . ' activity for resource ' . $activity->get('resource') . ': ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Normalize the activitypub.base_path setting: leading slash, no trailing
     * slash, an unset or empty value falls back to the default. Shared by the
     * plugin, config/settings.php and this service.
     */
    public static function normalizeBasePath(mixed $value = null): string
    {
        $path = trim((string)$value, '/');
        return $path === '' ? self::DEFAULT_BASE_PATH : '/' . $path;
    }

    /**
     * Resolve the attribution mode that decides who owns published activities.
     */
    public function getAttribution(): string
    {
        $attribution = (string)$this->getOption('attribution', [], self::ATTRIBUTION_SITE);
        $allowed = [self::ATTRIBUTION_SITE, self::ATTRIBUTION_AUTHOR, self::ATTRIBUTION_AUTHOR_WITH_FALLBACK];
        if (!in_array($attribution, $allowed, true)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: invalid activitypub.attribution value '{$attribution}', falling back to " . self::ATTRIBUTION_SITE . '.');
            return self::ATTRIBUTION_SITE;
        }
        return $attribution;
    }

    /**
     * Return the existing actor for a user id (ap_actor.user is unique), or create one.
     * $name is slugified for the username, $fullname is stored verbatim.
     */
    private function ensureActorForUser(int $userId, string $name, string $fullname = ''): ?Actor
    {
        // pre-install: the table resolver has not created the tables yet, so
        // the queries would fail silently and spam the log on every request
        if (!$this->tableExists(Actor::class)) {
            return null;
        }

        $actor = $this->modx->getObject(Actor::class, ['user' => $userId]);
        if ($actor) {
            return $actor;
        }

        $actor = $this->modx->newObject(Actor::class);
        $actor->set('user', $userId);
        $actor->set('username', $this->uniqueUsername($this->slugifyUsername($name)));
        $actor->set('fullname', mb_substr($fullname, 0, 100));
        $actor->set('type', 'Person');
        $actor->set('manuallyApprovesFollowers', 0);
        $actor->set('createdon', time());
        if (!$actor->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: failed to save the actor for user {$userId}.");
            return null;
        }
        return $actor;
    }

    /**
     * Reduce a name to a lowercase [a-z0-9-] username, falling back to "main"
     * when nothing usable remains. Public so the manager's create processor
     * derives the username the same way the automatic ensure logic does.
     */
    public function slugifyUsername(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        // leave room for collision suffixes within the varchar(100) column
        if (strlen($slug) > 90) {
            $slug = rtrim(substr($slug, 0, 90), '-');
        }
        return $slug === '' ? 'main' : $slug;
    }

    /**
     * Suffix a username with -2, -3, ... until no existing actor claims it.
     * Public so the manager's create processor derives the username the same
     * way the automatic ensure logic does.
     */
    public function uniqueUsername(string $username): string
    {
        $unique = $username;
        $suffix = 1;
        while ($this->modx->getCount(Actor::class, ['username' => $unique])) {
            $suffix++;
            $unique = $username . '-' . $suffix;
        }
        if ($unique !== $username) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: actor username '{$username}' is taken, using '{$unique}'.");
        }
        return $unique;
    }
}
