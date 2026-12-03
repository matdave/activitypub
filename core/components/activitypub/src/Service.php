<?php

namespace MatDave\ActivityPub;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Blocklist;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\RemoteObject;
use MatDave\MODXPackage\Service as BaseService;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use Throwable;

class Service extends BaseService
{
    public const VERSION = '0.6.1';

    /** Fallback for the activitypub.base_path setting when it is unset or unusable */
    public const DEFAULT_BASE_PATH = '/activitypub';

    /** The audience levels of the ActivityPub resource tab, stored in ap_resource */
    public const AUDIENCE_PUBLIC = 'public';
    public const AUDIENCE_UNLISTED = 'unlisted';
    public const AUDIENCE_FOLLOWERS = 'followers';

    /** The audience levels audienceFor() and createActivityRow() accept */
    public const AUDIENCES = [self::AUDIENCE_PUBLIC, self::AUDIENCE_UNLISTED, self::AUDIENCE_FOLLOWERS];

    /** The names of the template variables the pre-0.6.0 installs carried */
    public const TV_EXCLUDE = 'activitypubExclude';
    public const TV_AUDIENCE = 'activitypubAudience';
    public const TV_HASHTAGS = 'activitypubHashtags';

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

    private ?RemoteObject $remoteObject = null;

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
     * Test seam: inject a RemoteObject (or null to reset to the lazily created
     * one) so harnesses can run the outbound Like/Announce without network.
     */
    public function setRemoteObject(?RemoteObject $remoteObject): void
    {
        $this->remoteObject = $remoteObject;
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
     * Is the ap_resource table installed? One silent pre-flight so the
     * per-resource reads and writes of the plugin and the backfill no-op
     * quietly before the transport resolver has created the table.
     */
    public function resourceTableReady(): bool
    {
        return $this->tableExists(ResourceData::class);
    }

    /**
     * The ap_resource row of a resource, null when it has none. A missing
     * row is the default state: not excluded, public, no hashtags. Never
     * writes anything.
     */
    public function getResourceData(int $resourceId): ?ResourceData
    {
        if ($resourceId <= 0 || !$this->resourceTableReady()) {
            return null;
        }
        $row = $this->modx->getObject(ResourceData::class, ['resource' => $resourceId]);
        return $row instanceof ResourceData ? $row : null;
    }

    /**
     * The per-resource settings of a resource: its ap_resource row, with the
     * one-time lazy migration of the pre-0.6.0 template variables when the
     * resource has no row yet. The read the publish plugin (tree events)
     * and the backfill engine use.
     */
    public function resourceSettings(modResource $resource): ?ResourceData
    {
        $report = $this->migrateResourceTvs($resource);
        return $report['row'];
    }

    /**
     * Read-or-create the ap_resource row of a resource and apply the given
     * values — the save path of the resource tab. $audience must be a valid
     * level (or null to keep what the row carries), $hashtags the raw comma
     * list the tab posted (sanitized here, same limits as the old TV),
     * $exclude null keeps the stored checkbox.
     *
     * The returned row carries the applied values even when the save
     * failed, so the tab the manager posted still drives the addressing of
     * this save; only the persistence is lost (one warning).
     *
     * @return array{row: ?ResourceData, saved: bool}|null null when the
     *         table does not exist yet (the pre-install quiet skip)
     */
    public function saveResourceData(modResource $resource, ?string $audience = null, ?string $hashtags = null, ?bool $exclude = null): ?array
    {
        if (!$this->resourceTableReady()) {
            return null;
        }
        $row = $this->migrateResourceTvs($resource)['row'] ?? null;
        if (!$row instanceof ResourceData) {
            $row = $this->newResourceData((int)$resource->get('id'));
        }
        if ($audience !== null && in_array($audience, self::AUDIENCES, true)) {
            $row->set('audience', $audience);
        }
        if ($hashtags !== null) {
            $row->set('hashtags', json_encode(ActivityBuilder::parseHashtags($hashtags)));
        }
        if ($exclude !== null) {
            $row->set('exclude', $exclude ? 1 : 0);
        }
        if (!$row->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the ActivityPub settings of resource ' . $resource->get('id') . '.');
            return ['row' => $row, 'saved' => false];
        }
        return ['row' => $row, 'saved' => true];
    }

    /**
     * Drop the ap_resource row of a resource that is going away. The
     * cascade modResource.ondelete cannot give (the schema carries no
     * physical foreign keys) is this explicit removal on the delete path.
     */
    public function deleteResourceData(int $resourceId): void
    {
        $this->getResourceData($resourceId)?->remove();
    }

    /**
     * The one-time lazy migration of a resource's three template variables
     * (activitypubExclude / activitypubAudience / activitypubHashtags) into
     * an ap_resource row. The TV values are authoritative for this single
     * pass; a resource whose TVs are all defaults gets no row. A resource
     * that already has a row is left alone.
     *
     * The safety net of the bulk migration: whenever the 0.6.0 upgrade
     * migration has not run for a resource yet, its first save (or backfill)
     * carries the TV values over.
     *
     * @return array{status: string, row: ?ResourceData, had_tvs: bool, exclude: ?bool, audience: ?string, tags: ?string[]}
     *         status: existing | migrated | clean | would_migrate | failed | not_ready
     */
    public function migrateResourceTvs(modResource $resource, bool $dryRun = false): array
    {
        $report = ['status' => 'not_ready', 'row' => null, 'had_tvs' => false, 'exclude' => null, 'audience' => null, 'tags' => null];
        $resourceId = (int)$resource->get('id');
        if ($resourceId <= 0 || !$this->resourceTableReady()) {
            return $report;
        }
        $existing = $this->modx->getObject(ResourceData::class, ['resource' => $resourceId]);
        if ($existing instanceof ResourceData) {
            $report['status'] = 'existing';
            $report['row'] = $existing;
            return $report;
        }
        [$exclude, $audience, $tags, $hadError] = $this->readResourceTvs($resource);
        if ($hadError) {
            // a TV read that failed must not be read as a default: keep the
            // template variables so the pass can retry on the next upgrade
            $report['status'] = 'failed';
            return $report;
        }
        $report['had_tvs'] = $exclude !== null || $audience !== null || $tags !== null;
        $report['exclude'] = $exclude;
        $report['audience'] = $audience;
        $report['tags'] = $tags;
        if (!$report['had_tvs']) {
            $report['status'] = 'clean';
            return $report;
        }
        if ($dryRun) {
            $report['status'] = 'would_migrate';
            return $report;
        }
        $row = $this->newResourceData($resourceId);
        $row->set('exclude', $exclude ? 1 : 0);
        $row->set('audience', $audience ?? self::AUDIENCE_PUBLIC);
        $row->set('hashtags', json_encode($tags ?? []));
        $row->set('createdon', time());
        if (!$row->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the migrated settings of resource ' . $resourceId . '.');
            $report['status'] = 'failed';
            return $report;
        }
        $report['status'] = 'migrated';
        $report['row'] = $row;
        return $report;
    }

    /**
     * The bulk form of migrateResourceTvs(): carry the non-default template
     * variable values of every resource into ap_resource rows. The 0.6.0
     * upgrade migration runs this once, before the template variables are
     * removed; the dry run reports what it would write.
     *
     * @return array{scanned:int, migrated:int, would_migrate:int, skipped:int, failed:int, dry_run:bool, errors:string[]}
     */
    public function migrateAllResourceTvs(bool $dryRun = false): array
    {
        $summary = ['scanned' => 0, 'migrated' => 0, 'would_migrate' => 0, 'skipped' => 0, 'failed' => 0, 'dry_run' => $dryRun, 'errors' => []];
        if (!$this->resourceTableReady()) {
            $summary['errors'][] = 'the ap_resource table does not exist yet';
            return $summary;
        }
        foreach ($this->modx->getIterator(modResource::class) as $resource) {
            $summary['scanned']++;
            try {
                $report = $this->migrateResourceTvs($resource, $dryRun);
                $summary[match ($report['status']) {
                    'migrated' => 'migrated',
                    'would_migrate' => 'would_migrate',
                    'failed' => 'failed',
                    default => 'skipped',
                }]++;
                if ($report['status'] === 'failed') {
                    $summary['errors'][] = 'resource ' . (int)$resource->get('id') . ': the template variables could not be migrated';
                }
            } catch (Throwable $e) {
                $summary['failed']++;
                if (count($summary['errors']) < 50) {
                    $summary['errors'][] = 'resource ' . (int)$resource->get('id') . ': ' . $e->getMessage();
                }
            }
        }
        return $summary;
    }

    /**
     * A fresh ap_resource row for a resource, unsaved.
     */
    private function newResourceData(int $resourceId): ResourceData
    {
        $row = $this->modx->newObject(ResourceData::class);
        $row->set('resource', $resourceId);
        $row->set('exclude', 0);
        $row->set('audience', self::AUDIENCE_PUBLIC);
        $row->set('hashtags', json_encode([]));
        $row->set('createdon', time());
        return $row;
    }

    /**
     * The three template variable values of a resource for the migration
     * pass: each null when the TV is missing or at its default. The
     * hashtags come back sanitized (the TV stored the sanitized comma list,
     * parsing it again is idempotent). $hadError is true when a read threw
     * — a failed read is a migration failure, never a default.
     *
     * @return array{0:?bool,1:?string,2:string[]|null,3:bool}
     */
    private function readResourceTvs(modResource $resource): array
    {
        $exclude = null;
        $audience = null;
        $tags = null;
        $hadError = false;
        try {
            if ((bool)$resource->getTVValue(self::TV_EXCLUDE)) {
                $exclude = true;
            }
        } catch (Throwable) {
            $hadError = true;
        }
        try {
            $raw = (string)$resource->getTVValue(self::TV_AUDIENCE);
            if (in_array($raw, self::AUDIENCES, true) && $raw !== self::AUDIENCE_PUBLIC) {
                $audience = $raw;
            }
        } catch (Throwable) {
            $hadError = true;
        }
        try {
            $rawTags = $resource->getTVValue(self::TV_HASHTAGS);
            $tags = ActivityBuilder::parseHashtags(is_string($rawTags) ? $rawTags : null);
            if ($tags === []) {
                $tags = null;
            }
        } catch (Throwable) {
            $hadError = true;
        }
        return [$exclude, $audience, $tags, $hadError];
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

    private function getRemoteObject(): RemoteObject
    {
        return $this->remoteObject ??= new RemoteObject($this->modx);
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
     * Like a remote post from a local actor. The Like is addressed to the
     * remote actor the post is attributed to, delivered signed to its inbox
     * and recorded in ap_outbound; the Undo the manager can later send
     * re-embeds the exact stored JSON. Refusals (already liked, blocked
     * host, placeholder base, unfetchable remote) happen before anything is
     * delivered, and no refusable branch ever writes a row.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     *         ($error is a lexicon key of the activitypub.remote_err_* strings)
     */
    public function sendLike(Actor $actor, string $objectUrl): array
    {
        $owner = $this->ownerUri($actor);
        if (($error = $this->outboundPreflight()) !== null) {
            return ['ok' => false, 'status' => null, 'error' => $error];
        }
        if (($error = $this->outboundBlocked($objectUrl)) !== null) {
            return ['ok' => false, 'status' => null, 'error' => $error];
        }
        $doc = $this->fetchOutboundObject($objectUrl);
        if ($doc === null) {
            return ['ok' => false, 'status' => null, 'error' => 'remote_unreachable'];
        }
        // the document's own id is the canonical object URI every layer keys on
        $objectUri = RemoteObject::canonicalUri($doc, $objectUrl);
        $remoteActorUri = RemoteObject::attributedTo($doc) ?? '';
        if ($this->modx->getCount(Outbound::class, ['actor' => $actor->get('id'), 'type' => 'Like', 'object' => $objectUri])) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: {$owner} already liked {$objectUri}, no second Like sent.");
            return ['ok' => false, 'status' => null, 'error' => 'already_liked'];
        }
        $like = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#likes/' . md5($objectUri),
            'type' => 'Like',
            'actor' => $owner,
            'object' => $objectUri,
            'to' => [$remoteActorUri],
        ];
        $result = $this->deliverOutbound($like, $actor, $remoteActorUri, false);
        if (empty($result['ok'])) {
            return $result;
        }
        return $this->storeOutbound($actor, 'Like', $objectUri, $remoteActorUri, $like, $result['status']);
    }

    /**
     * Boost (Announce) a remote post from a local actor. The Announce is
     * public-addressed (to the Public audience, cc the followers collection)
     * and delivered through the shared pipeline: the remote actor's inbox
     * plus the inboxes of the actor's approved followers (the Public
     * audience itself is skipped). Recorded in ap_outbound like a Like.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function sendAnnounce(Actor $actor, string $objectUrl): array
    {
        $owner = $this->ownerUri($actor);
        if (($error = $this->outboundPreflight()) !== null) {
            return ['ok' => false, 'status' => null, 'error' => $error];
        }
        if (($error = $this->outboundBlocked($objectUrl)) !== null) {
            return ['ok' => false, 'status' => null, 'error' => $error];
        }
        $doc = $this->fetchOutboundObject($objectUrl);
        if ($doc === null) {
            return ['ok' => false, 'status' => null, 'error' => 'remote_unreachable'];
        }
        $objectUri = RemoteObject::canonicalUri($doc, $objectUrl);
        $remoteActorUri = RemoteObject::attributedTo($doc) ?? '';
        if ($this->modx->getCount(Outbound::class, ['actor' => $actor->get('id'), 'type' => 'Announce', 'object' => $objectUri])) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: {$owner} already boosted {$objectUri}, no second Announce sent.");
            return ['ok' => false, 'status' => null, 'error' => 'already_announced'];
        }
        $announce = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#announces/' . md5($objectUri),
            'type' => 'Announce',
            'actor' => $owner,
            'object' => $objectUri,
            'to' => [ActivityBuilder::PUBLIC_AUDIENCE],
            'cc' => [$owner . '/followers'],
        ];
        $result = $this->deliverOutbound($announce, $actor, $remoteActorUri, true, [$remoteActorUri, $owner . '/followers']);
        if (empty($result['ok'])) {
            return $result;
        }
        return $this->storeOutbound($actor, 'Announce', $objectUri, $remoteActorUri, $announce, $result['status']);
    }

    /**
     * Retract a stored Like/Announce federatedly: the Undo re-embeds the
     * exact JSON of the original activity (from ap_outbound.payload) and is
     * delivered to the original recipient set. The row is removed only when
     * the delivery was accepted — a failed Undo keeps the payload, so the
     * manager can retry (and the liked collection stays truthful). The
     * inbound rows are never touched: an Undo here is always about our own
     * outbound activity.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function sendUndo(Actor $actor, string $type, string $objectUrl): array
    {
        $owner = $this->ownerUri($actor);
        if (!in_array($type, ['Like', 'Announce'], true)) {
            return ['ok' => false, 'status' => null, 'error' => 'not_found'];
        }
        if (($error = $this->outboundPreflight()) !== null) {
            return ['ok' => false, 'status' => null, 'error' => $error];
        }
        $row = $this->modx->getObject(Outbound::class, ['actor' => $actor->get('id'), 'type' => $type, 'object' => $objectUrl]);
        if (!$row) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: {$owner} holds no stored {$type} of {$objectUrl}, nothing to undo.");
            return ['ok' => false, 'status' => null, 'error' => 'not_found'];
        }
        $original = json_decode((string)$row->get('payload'), true);
        $remoteActorUri = (string)$row->get('remoteactor');
        if (!is_array($original) || $remoteActorUri === '') {
            // an unusable payload can never be undone federatedly; the row is
            // kept so nothing is lost, the manager may remove it locally
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: the stored {$type} of {$objectUrl} carries no usable payload, the Undo is refused and the record kept.");
            return ['ok' => false, 'status' => null, 'error' => 'undo_failed'];
        }
        $undo = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#undo/' . md5($type . $objectUrl),
            'type' => 'Undo',
            'actor' => $owner,
            'object' => $original,
        ];
        // the recipient set of the original send, minus the Public audience:
        // a Like went to the remote actor's inbox only, an Announce also went
        // to the followers collection (resolveInboxes expands it again)
        $recipients = [$remoteActorUri];
        if ($type === 'Announce') {
            $recipients[] = $owner . '/followers';
        }
        $result = $this->deliverOutbound($undo, $actor, $remoteActorUri, $type === 'Announce', $recipients);
        if (empty($result['ok'])) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: the Undo of the {$type} of {$objectUrl} was not delivered, the record is kept.");
            return ['ok' => false, 'status' => $result['status'], 'error' => 'undo_failed'];
        }
        $row->remove();
        return ['ok' => true, 'status' => $result['status'], 'error' => null];
    }

    /**
     * The shared pre-flight of the outbound senders: the tables must exist
     * and the effective base URL must be real — the backfill engine's
     * placeholder rule, applied to a feature that federates and writes rows.
     * Returns the lexicon error key or null when the send may proceed.
     */
    private function outboundPreflight(): ?string
    {
        if (!$this->tablesReady()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ActivityPub tables do not exist yet, the outbound Like/Announce is refused.');
            return 'not_ready';
        }
        if ($this->isPlaceholderBase()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the site_url "' . $this->siteUrl() . '" is a placeholder, the outbound Like/Announce is refused (no delivery, no record).');
            return 'placeholder_base';
        }
        return null;
    }

    /**
     * The host of the remote post must not be blocklisted — checked before
     * any HTTP, so a blocked host costs no fetch.
     */
    private function outboundBlocked(string $objectUrl): ?string
    {
        if ((new Blocklist($this->modx))->isBlocked($objectUrl)) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: remote post ' . $objectUrl . ' lives on a blocked host, the Like/Announce is refused before any HTTP.');
            return 'blocked_host';
        }
        return null;
    }

    private function fetchOutboundObject(string $objectUrl): ?array
    {
        try {
            return $this->getRemoteObject()->fetch($objectUrl);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch the remote object ' . $objectUrl . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Deliver one outbound activity document. A Like (and the Undo of a
     * Like) goes to the remote actor's personal inbox; a fanout (the
     * Announce, and the Undo of an Announce) resolves $recipients through
     * the shared delivery pipeline, which expands the followers URI into the
     * approved followers and skips the Public audience. The fanout send is
     * ok when at least one resolved inbox accepted it — failures stay logged
     * per inbox by the delivery.
     *
     * @param string[] $recipients used by the fanout only
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    private function deliverOutbound(array $doc, Actor $actor, string $remoteActorUri, bool $fanout, array $recipients = []): array
    {
        try {
            if (!$fanout) {
                $inbox = $this->outboundInbox($remoteActorUri);
                if ($inbox === '') {
                    return ['ok' => false, 'status' => null, 'error' => 'remote_unreachable'];
                }
                $result = $this->getDelivery()->deliverToInbox($inbox, $doc, $actor);
                return ['ok' => (bool)$result['ok'], 'status' => $result['status'] ?? null, 'error' => $result['ok'] ? null : 'remote_unreachable'];
            }
            // the row is unsaved and only satisfies the deliver() signature
            // (its id appears in one budget-exceeded log line)
            $results = $this->getDelivery()->deliver($this->modx->newObject(Activity::class), $actor, $doc, $recipients);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to send the outbound activity: ' . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => 'remote_unreachable'];
        }
        $ok = false;
        $firstSuccess = null;
        $firstAny = null;
        foreach ($results as $result) {
            $firstAny ??= $result['status'] ?? null;
            if (!empty($result['ok'])) {
                $ok = true;
                $firstSuccess ??= $result['status'] ?? null;
            }
        }
        return ['ok' => $ok, 'status' => $firstSuccess ?? $firstAny, 'error' => $ok ? null : 'remote_unreachable'];
    }

    /**
     * The inbox of a remote actor document: sharedInbox wins, personal
     * inbox otherwise — the same resolution the delivery uses for followers.
     */
    private function outboundInbox(string $remoteActorUri): string
    {
        $remote = $this->getDelivery()->fetchActor($remoteActorUri);
        if ($remote === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$remoteActorUri} could not be fetched for the outbound delivery.");
            return '';
        }
        $inbox = $remote['inbox'] ?? null;
        if (!is_string($inbox) || $inbox === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$remoteActorUri} exposes no inbox, nothing to deliver to.");
            return '';
        }
        return $inbox;
    }

    private function storeOutbound(Actor $actor, string $type, string $objectUri, string $remoteActorUri, array $doc, ?int $status): array
    {
        $row = $this->modx->newObject(Outbound::class);
        $row->set('actor', (int)$actor->get('id'));
        $row->set('type', $type);
        $row->set('object', $objectUri);
        $row->set('remoteactor', $remoteActorUri);
        $row->set('payload', json_encode($doc));
        $row->set('createdon', time());
        if (!$row->save()) {
            // the activity was sent but not recorded: report the failure so
            // the manager can retry (the duplicate guard prevents a second
            // Like once the row exists)
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: the {$type} of {$objectUri} was sent but could not be recorded.");
            return ['ok' => false, 'status' => $status, 'error' => 'save_failed'];
        }
        return ['ok' => true, 'status' => $status, 'error' => null];
    }

    /**
     * The local actor URI: site_url + activitypub.base_path + /users/{username}.
     * The ONE owner-URI formula of this extra: the service, Delivery, the
     * inbox handlers, TargetResolver and the manager controllers all build
     * through ownerUriFor() and parse back through usernameFromOwnerUri().
     *
     * The env mirror ACTIVITYPUB_BASE_PATH (base_path_manage in
     * core/components/activitypub/config/settings.php) stays ONLY there: it
     * covers the Slim route boot, which runs before MODX can serve the
     * activitypub.base_path setting. Everything that runs after the modX
     * initialize reads the setting through these helpers.
     */
    public static function ownerUriFor(modX $modx, string $username): string
    {
        return rtrim((string)$modx->getOption('site_url', null, ''), '/')
            . self::normalizeBasePath($modx->getOption('activitypub.base_path', null, null))
            . '/users/' . $username;
    }

    /**
     * The local actor URI of an actor — the shared builder.
     */
    public function ownerUri(Actor $actor): string
    {
        return self::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    /**
     * Parse a known owner URI back to its username, strictly: only a URI
     * whose scheme, host, port and site path match the effective site_url +
     * activitypub.base_path resolves, everything else (a remote actor, a
     * URI built for another base path) is null. The one owner-URI parser,
     * shared by the inbox handlers and TargetResolver.
     */
    public static function usernameFromOwnerUri(modX $modx, ?string $uri): ?string
    {
        if ($uri === null || trim($uri) === '') {
            return null;
        }
        $base = parse_url(rtrim((string)$modx->getOption('site_url', null, ''), '/'));
        $parts = parse_url(trim($uri));
        if (!is_array($base) || !is_array($parts) || empty($parts['host']) || empty($base['host'])) {
            return null;
        }
        if (strtolower((string)$parts['host']) !== strtolower((string)$base['host'])) {
            return null;
        }
        $basePort = isset($base['port']) ? (string)$base['port'] : null;
        $uriPort = isset($parts['port']) ? (string)$parts['port'] : null;
        if ($basePort !== $uriPort) {
            return null;
        }
        $baseScheme = strtolower((string)($base['scheme'] ?? ''));
        $uriScheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($baseScheme === '' || $uriScheme === '' || $baseScheme !== $uriScheme) {
            return null;
        }
        $path = (is_string($base['path'] ?? null) ? rtrim($base['path'], '/') : '')
            . self::normalizeBasePath($modx->getOption('activitypub.base_path', null, null));
        if (!preg_match('~^' . preg_quote($path, '~') . '/users/([\w\-]+)$~', (string)($parts['path'] ?? ''), $matches)) {
            return null;
        }
        return $matches[1];
    }

    /**
     * The username a known owner URI belongs to, or null when the URI was
     * not built by ownerUriFor().
     */
    public function ownerFromUri(?string $uri): ?string
    {
        return self::usernameFromOwnerUri($this->modx, $uri);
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
     * publish plugin passes the level resolved from the resource's
     * ap_resource row, the backfill keeps the public default — backfilled
     * posts are public by definition, the tab is where the audience is set
     * going forward.
     *
     * $contentHash is the signature over the inputs that change the
     * federated object (ActivityBuilder::contentSignature()); it feeds the
     * no-op Update suppression of the publish plugin. A Delete row never
     * carries one.
     *
     * @param string $action the activity action, e.g. Create
     * @param string $type the object type, e.g. Note
     * @param string $audience the audience level: public, unlisted or followers
     * @param string|null $contentHash the content signature of the row
     * @return Activity|null the saved row, null when the save failed
     */
    public function createActivityRow(
        int $resourceId,
        Actor $actor,
        string $action = ActivityBuilder::ACTION_CREATE,
        string $type = ActivityBuilder::OBJECT_TYPE,
        string $audience = self::AUDIENCE_PUBLIC,
        ?string $contentHash = null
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
        $activity->set('contenthash', $contentHash);
        if (!$activity->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the ' . $action . ' activity for resource ' . $resourceId . '.');
            return null;
        }

        return $activity;
    }

    /**
     * The content hash of the newest Create/Update row of a resource and
     * actor, null when it has none — also null for a row written before the
     * hash column existed, so the first save after the upgrade always
     * federates one Update and stores the hash.
     */
    public function latestContentHash(int $resourceId, int $actorId): ?string
    {
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'resource' => $resourceId,
            'actor' => $actorId,
            'action:IN' => [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE],
        ]);
        $c->sortby('createdon', 'DESC');
        $c->sortby('id', 'DESC');
        $c->limit(1);
        foreach ($this->modx->getIterator(Activity::class, $c) as $row) {
            $hash = (string)$row->get('contenthash');
            return $hash === '' ? null : $hash;
        }
        return null;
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
