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
    public const VERSION = '0.4.0';

    /** Fallback for the activitypub.base_path setting when it is unset or unusable */
    public const DEFAULT_BASE_PATH = '/activitypub';

    /** The audience levels of the activitypubAudience TV, shared with the resource tab */
    public const AUDIENCE_PUBLIC = 'public';
    public const AUDIENCE_UNLISTED = 'unlisted';
    public const AUDIENCE_FOLLOWERS = 'followers';

    /** The audience levels audienceFor() and createActivityRow() accept */
    public const AUDIENCES = [self::AUDIENCE_PUBLIC, self::AUDIENCE_UNLISTED, self::AUDIENCE_FOLLOWERS];

    public const ATTRIBUTION_SITE = 'site';
    public const ATTRIBUTION_AUTHOR = 'author';
    public const ATTRIBUTION_AUTHOR_WITH_FALLBACK = 'author_with_fallback';

    /** The actor types the manager's create and update processors accept */
    public const ACTOR_TYPES = ['Application', 'Group', 'Organization', 'Person', 'Service'];

    /** The hosts that mean "this site has no public address" */
    public const PLACEHOLDER_HOSTS = ['localhost', '127.0.0.1', '::1', '0.0.0.0'];

    /** The reserved domains that never host a real site (RFC 2606, RFC 6761) */
    private const RESERVED_HOSTS = '/(^|\.)(example\.(com|org|net))$/';

    /** The reserved top level domains that never host a real site */
    private const RESERVED_SUFFIXES = ['.local', '.test', '.invalid'];

    public $namespace = 'activitypub';

    private ?Delivery $delivery = null;

    /** tableExists() results, memoized per service instance (one request) */
    private array $tableProbes = [];

    /** the placeholder warning is logged once per run, not once per row */
    private bool $placeholderWarned = false;

    /** the parsed activitypub.templates gate, memoized per service instance (one request) */
    private ?array $templateGate = null;

    /** the raw activitypub.templates value the memoized gate was parsed from */
    private ?string $templateGateRaw = null;

    /** the template filter problems are warned once per run, not once per resource */
    private bool $templateInvalidWarned = false;
    private bool $templateMixedWarned = false;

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
        return $this->siteUrl()
            . self::normalizeBasePath($this->getOption('base_path', [], null))
            . '/users/' . $actor->get('username');
    }

    /**
     * The base URL of the site: the site_url option without its trailing
     * slash. The override of a run (Service::overrideSiteUrl()) wins over the
     * configured value, because it writes the in-memory config of the modX
     * instance.
     */
    public function siteUrl(): string
    {
        return rtrim((string)$this->modx->getOption('site_url', null, ''), '/');
    }

    /**
     * Override the base URL of the site for this request only.
     *
     * xPDO::setOption() writes the in-memory config of the modX instance
     * (vendor/xpdo/xpdo/src/xPDO/xPDO.php:749-751) and nothing else: the
     * site_url system setting in the database is not touched, so the override
     * never leaves the request. Everything that derives from the base URL
     * (the owner URI, the followers collection and the resource URLs of
     * modContext::makeUrl()) follows the override.
     */
    public function overrideSiteUrl(string $url): void
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            return;
        }
        $this->modx->setOption('site_url', $url);
    }

    /**
     * The host of a base URL, lowercased and without the port. Empty when the
     * URL carries no host at all.
     */
    public static function hostOf(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        // a base URL without a scheme is a host on its own
        $parts = parse_url(str_contains($url, '://') ? $url : '//' . $url);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        return strtolower(trim((string)$host, '[]'));
    }

    /**
     * Is this base URL a placeholder: no host at all, localhost, a bare IP
     * address or a reserved example domain?
     *
     * MODX derives the site_url from the incoming request when the install
     * carries no site_url of its own (core/docs/config.inc.tpl:66-80), so a
     * command line run falls back to the base URL of the install, which is
     * http://localhost on a command line install. Such a base must never be
     * advertised to a remote server.
     */
    public static function isPlaceholderUrl(string $url): bool
    {
        $host = self::hostOf($url);
        if ($host === '') {
            return true;
        }
        if (in_array($host, self::PLACEHOLDER_HOSTS, true)) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        foreach (self::RESERVED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        return (bool)preg_match(self::RESERVED_HOSTS, $host);
    }

    /**
     * Is the base URL of this site a placeholder?
     */
    public function isPlaceholderBase(): bool
    {
        return self::isPlaceholderUrl($this->siteUrl());
    }

    /**
     * The cc audience of a row for an actor: the actor's followers collection,
     * or an empty list on a placeholder base (see followersAudienceFor()).
     * Kept for the backfill's cc repair; the rows themselves are addressed by
     * audienceFor().
     */
    public function followersAudience(Actor $actor): array
    {
        return $this->followersAudienceFor($this->ownerUri($actor));
    }

    /**
     * The followers audience of an owner URI: [owner/followers], or an empty
     * list when the base URL of the site is a placeholder. The one
     * implementation of the placeholder rule behind followersAudience() and
     * audienceFor(), so no branch can reintroduce the bogus followers URL.
     */
    private function followersAudienceFor(string $owner): array
    {
        if ($this->isPlaceholderBase()) {
            $this->warnPlaceholderBase();
            return [];
        }
        return [$owner . '/followers'];
    }

    /**
     * The to/cc addressing and the public flag of an audience level: the one
     * place an audience level becomes addressing, and createActivityRow() the
     * only row writer that uses it, so no branch can disagree.
     *
     * | level     | to          | cc          | public | outbox               |
     * | --------- | ----------- | ----------- | ------ | -------------------- |
     * | public    | [Public]    | [followers] | 1      | listed (the default) |
     * | unlisted  | [followers] | [Public]    | 1      | listed               |
     * | followers | [followers] | []          | 0      | **not listed**       |
     *
     * A followers-only row carries public 0, so the public outbox (which
     * filters public=1) never serves it, while the delivery still resolves
     * the followers of the to into their inboxes. An unlisted post keeps the
     * Mastodon shape: public for everyone who has the URI, pushed only to the
     * followers.
     *
     * The placeholder rule of followersAudience() applies on EVERY branch: on
     * a placeholder base the followers URL is omitted everywhere, so a
     * followers-only row on such a base carries to [] and cc [] and delivers
     * nothing — a bogus followers URL is never written, and the row stays a
     * purely local record.
     */
    public function audienceFor(string $level, string $owner): array
    {
        if (!in_array($level, self::AUDIENCES, true)) {
            $level = self::AUDIENCE_PUBLIC;
        }
        $followers = $this->followersAudienceFor($owner);
        return match ($level) {
            self::AUDIENCE_UNLISTED => [
                'to' => $followers,
                'cc' => [ActivityBuilder::PUBLIC_AUDIENCE],
                'public' => 1,
            ],
            self::AUDIENCE_FOLLOWERS => [
                'to' => $followers,
                'cc' => [],
                'public' => 0,
            ],
            default => [
                'to' => [ActivityBuilder::PUBLIC_AUDIENCE],
                'cc' => $followers,
                'public' => 1,
            ],
        };
    }

    /**
     * Warn once per run that the base URL of the site is a placeholder.
     */
    private function warnPlaceholderBase(): void
    {
        if ($this->placeholderWarned) {
            return;
        }
        $this->placeholderWarned = true;
        $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the site_url "' . $this->siteUrl() . '" is a placeholder, the followers collection is left out of the cc of the activities.');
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
     * $audience is the audience level of the row (see audienceFor()): the
     * publish plugin passes the level resolved from the resource tab's
     * activitypubAudience TV, the backfill keeps the public default —
     * backfilled posts are public by definition, the tab is where the
     * audience is set going forward.
     *
     * @param string $action the activity action, e.g. Create
     * @param string $type the object type, e.g. Note
     * @param string $audience the audience level: public, unlisted or followers
     * @return Activity|null the saved row, null when the save failed
     */
    public function createActivityRow(
        int $resourceId,
        Actor $actor,
        string $action = ActivityBuilder::ACTION_CREATE,
        string $type = ActivityBuilder::OBJECT_TYPE,
        string $audience = self::AUDIENCE_PUBLIC
    ): ?Activity {
        $addressing = $this->audienceFor($audience, $this->ownerUri($actor));
        $activity = $this->modx->newObject(Activity::class);
        $activity->set('action', $action);
        $activity->set('type', $type);
        $activity->set('resource', $resourceId);
        $activity->set('actor', $actor->get('id'));
        $activity->set('sensitive', 0);
        $activity->set('public', $addressing['public']);
        $activity->set('createdon', time());
        $activity->set('to', json_encode($addressing['to']));
        $activity->set('cc', json_encode($addressing['cc']));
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
     * May a resource of this template publish? The activitypub.templates
     * setting decides: empty publishes every template, a list of positive
     * ids is an allowlist, any negative id turns the list into an exclusion
     * (all templates except the negated ones; template id 0 is a resource
     * without a template). Entries that are not ids are ignored with one
     * warning, positive entries in an exclusion list are ignored with one.
     *
     * Publication is the only thing the gate is asked about: a retraction
     * (the Delete row of a previously published resource) is never gated.
     *
     * The one publication gate of the publish plugin and the backfill
     * engine, so a backfilled post follows the same filter as a published
     * one.
     */
    public function templateAllowed(int $templateId): bool
    {
        $gate = $this->templateGate();
        return match ($gate['mode']) {
            'allow' => in_array($templateId, $gate['ids'], true),
            'exclude' => !in_array($templateId, $gate['ids'], true),
            default => true,
        };
    }

    /**
     * The parsed gate of activitypub.templates, memoized per service
     * instance (one request) and re-parsed only when the raw value changes.
     */
    private function templateGate(): array
    {
        $raw = trim((string)$this->getOption('templates', [], ''));
        if ($this->templateGate !== null && $this->templateGateRaw === $raw) {
            return $this->templateGate;
        }
        $this->templateGateRaw = $raw;
        return $this->templateGate = $this->parseTemplateGate($raw);
    }

    /**
     * Parse the template list: ids separated by commas and/or whitespace,
     * an optional leading minus making an id an exclusion.
     */
    private function parseTemplateGate(string $raw): array
    {
        if ($raw === '') {
            return ['mode' => 'all', 'ids' => []];
        }
        $positive = [];
        $negative = [];
        $invalid = [];
        foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('/^\d+$/', $token)) {
                $positive[] = (int)$token;
            } elseif (preg_match('/^-\d+$/', $token)) {
                $negative[] = (int)substr($token, 1);
            } else {
                $invalid[] = $token;
            }
        }
        if ($invalid !== [] && !$this->templateInvalidWarned) {
            $this->templateInvalidWarned = true;
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: the activitypub.templates setting carries the entries '" . implode("', '", $invalid) . "' that are not template ids, they are ignored.");
        }
        // any negative entry makes the whole list an exclusion list
        if ($negative !== []) {
            if ($positive !== [] && !$this->templateMixedWarned) {
                $this->templateMixedWarned = true;
                $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: the activitypub.templates setting mixes positive and negative entries, it is read as an exclusion list and the positive entries '" . implode("', '", $positive) . "' are ignored.");
            }
            return ['mode' => 'exclude', 'ids' => array_values(array_unique($negative))];
        }
        // no usable entry filters nothing, it never blackholes the whole feed
        if ($positive === []) {
            return ['mode' => 'all', 'ids' => []];
        }
        return ['mode' => 'allow', 'ids' => array_values(array_unique($positive))];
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
