<?php

namespace MatDave\ActivityPub;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ActorAlias;
use MatDave\ActivityPub\Model\Credential;
use MatDave\ActivityPub\Model\Delivery as DeliveryRow;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\ActorDirectory;
use MatDave\ActivityPub\Utils\ActorDocument;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\Blocklist;
use MatDave\ActivityPub\Utils\CrosspostContent;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MatDave\ActivityPub\Utils\MastodonClient;
use MatDave\ActivityPub\Utils\Notifications;
use MatDave\ActivityPub\Utils\OutboundApproval;
use MatDave\ActivityPub\Utils\Permissions;
use MatDave\ActivityPub\Utils\RemoteObject;
use MatDave\ActivityPub\Utils\SecretBox;
use MatDave\ActivityPub\Utils\StatusAttachments;
use MatDave\ActivityPub\Utils\StatusContent;
use MatDave\MODXPackage\Service as BaseService;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

class Service extends BaseService
{
    public const VERSION = '1.0.0-pl';

    /** Fallback for the activitypub.base_path setting when it is unset or unusable */
    public const DEFAULT_BASE_PATH = '/activitypub';

    /** The audience levels of the ActivityPub resource tab, stored in ap_resource */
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

    /** The ap_delivery statuses that block the purge of a soft-deleted actor */
    public const BLOCKING_DELIVERY_STATUSES = ['pending', 'sending'];

    /** Seconds the one-off manager delete action spends draining its Deletes */
    public const ACTOR_DELETE_BUDGET = 30.0;

    /** The most cross-post rows one publish or worker run drains */
    public const CROSSPOST_BATCH = 20;

    /** The cross-post drain share of a publish (the AP delivery has its own) */
    public const CROSSPOST_BUDGET = 3.0;

    /** The longest username a rename accepts (room for the varchar(100) column) */
    public const USERNAME_MAX_LENGTH = 90;

    /** The only characters a username may carry: the owner-URI and route shapes */
    public const USERNAME_PATTERN = '/^[a-z0-9-]+$/';

    /** The reserved domains that never host a real site (RFC 2606, RFC 6761) */
    private const RESERVED_HOSTS = '/(^|\.)(example\.(com|org|net))$/';

    /** The reserved top level domains that never host a real site */
    private const RESERVED_SUFFIXES = ['.local', '.test', '.invalid'];

    public $namespace = 'activitypub';

    private ?Delivery $delivery = null;

    private ?RemoteObject $remoteObject = null;

    private ?DeliveryQueue $queue = null;

    private ?CrosspostQueue $crossposts = null;

    private ?MastodonClient $mastodonClient = null;

    private ?SecretBox $secretBox = null;

    private ?ActorDirectory $directory = null;

    private ?ActorDocument $actorDocument = null;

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
     * Test seam: inject the delivery queue (or null to reset to the lazily
     * created one) so the actor deletion path can run without a database.
     */
    public function setDeliveryQueue(?DeliveryQueue $queue): void
    {
        $this->queue = $queue;
    }

    /**
     * Test seam: inject the cross-post queue (or null to reset the lazily
     * created one) so the publish and worker paths run without a database.
     */
    public function setCrosspostQueue(?CrosspostQueue $queue): void
    {
        $this->crossposts = $queue;
    }

    /** Test seam: inject the Mastodon client (or null to reset it). */
    public function setMastodonClient(?MastodonClient $client): void
    {
        $this->mastodonClient = $client;
    }

    /** Test seam: inject the credential cipher (or null to reset it). */
    public function setSecretBox(?SecretBox $box): void
    {
        $this->secretBox = $box;
    }

    /**
     * Ensure the actor owned by the site user (activitypub.site_user) exists,
     * creating it on first run. A soft-deleted site actor is not resurrected:
     * the call returns null until its deletedon is cleared (or it is purged).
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
     * Does the ap_actor table carry the deletedon column yet? The column
     * arrives with the next package upgrade; until then every soft-delete
     * filter must read as "nothing is deleted" instead of comparing against
     * a missing column (which would silently empty the manager grid).
     * Memoized per service instance like tableExists().
     */
    public function actorSoftDeleteReady(): bool
    {
        $probe = self::class . '::deletedon';
        if (array_key_exists($probe, $this->tableProbes)) {
            return $this->tableProbes[$probe];
        }
        $this->tableProbes[$probe] = false;
        if (!$this->tableExists(Actor::class)) {
            return false;
        }
        try {
            $pdo = $this->modx->pdo ?? null;
            if (!$pdo) {
                $this->modx->connect();
                $pdo = $this->modx->pdo ?? null;
            }
            if (!$pdo) {
                return false;
            }
            $table = $this->modx->getTableName(Actor::class);
            if (!is_string($table) || $table === '') {
                return false;
            }
            if ($table[0] !== '`') {
                $table = '`' . trim($table, '`') . '`';
            }
            $stmt = @$pdo->query("SHOW COLUMNS FROM {$table} LIKE 'deletedon'");
            if (!$stmt) {
                return false;
            }
            // a real PDOStatement answers with the column name; a driver that
            // cannot answer at all is treated as upgraded (the table probe won)
            $this->tableProbes[$probe] = method_exists($stmt, 'fetchColumn')
                ? $stmt->fetchColumn() === 'deletedon'
                : true;
        } catch (Throwable) {
            // fail-safe: an unreadable column means "not deleted"
        }
        return $this->tableProbes[$probe];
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
     * Is the ap_status table installed? Ad-hoc statuses ship with the same
     * package upgrade as the table, so a pre-upgrade request answers null
     * instead of querying a missing table.
     */
    public function statusTableReady(): bool
    {
        return $this->tableExists(Status::class);
    }

    /**
     * Is the ap_notification table installed? The review-box notifications
     * ship with the 0.17.0 package upgrade; before it the writers, deletes
     * and counts no-op quietly instead of querying a missing table.
     */
    public function notificationsReady(): bool
    {
        return $this->tableExists(\MatDave\ActivityPub\Model\Notification::class);
    }

    /**
     * Is the ap_actor_alias table installed? Renamed usernames live there;
     * before the 0.14.0 upgrade no alias can exist, so the resolver reads the
     * current names only and renameActor() refuses instead of half-renaming.
     */
    public function actorAliasReady(): bool
    {
        return $this->getDirectory()->aliasesReady();
    }

    /**
     * The actor a username names — its current username first, then a retired
     * one (ap_actor_alias). Case-insensitive in both directions, matching
     * MySQL's collation; the caller compares the actor's canonical username
     * with the requested name to decide whether a redirect is due.
     */
    public function actorForUsername(string $username): ?Actor
    {
        return $this->getDirectory()->forUsername($username);
    }

    /**
     * The retired usernames of an actor, oldest first.
     *
     * @return string[]
     */
    public function retiredUsernames(Actor $actor): array
    {
        return $this->getDirectory()->aliasesFor($actor);
    }

    /**
     * Is a username claimed by a current actor or a retired one? The
     * anti-impersonation rule behind allocation and rename.
     *
     * $exceptActorId exempts the retired names of one actor. Only the rename
     * passes it (reclaiming an own former name); new-actor allocation calls
     * this with no exemption, so every alias stays reserved.
     */
    public function usernameTaken(string $username, ?int $exceptActorId = null): bool
    {
        return $this->getDirectory()->isTaken($username, $exceptActorId);
    }

    /**
     * The ownership invariant of an ap_activity row: exactly one of the
     * resource id (>0) or the status id (>0) is set. Dateless rows (both 0)
     * cannot render an object; setting both would make the target and the
     * audience ambiguous. Enforced by createActivityRow() on every write.
     */
    public static function singleTarget(int $resourceId, int $statusId): bool
    {
        return ($resourceId > 0) !== ($statusId > 0);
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
     * The per-resource settings of a resource: its ap_resource row, null
     * when it has none. A missing row is the default state (not excluded,
     * public, no hashtags) — there is no migration to fall back to. The
     * read the publish plugin (tree events) and the backfill engine use.
     */
    public function resourceSettings(modResource $resource): ?ResourceData
    {
        return $this->getResourceData((int)$resource->get('id'));
    }

    /**
     * Read-or-create the ap_resource row of a resource and apply the given
     * values — the save path of the resource tab. $audience must be a valid
     * level (or null to keep what the row carries), $hashtags the raw comma
     * list the tab posted (sanitized here), $exclude null keeps the stored
     * checkbox.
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
        $row = $this->getResourceData((int)$resource->get('id'));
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

    private function getQueue(): DeliveryQueue
    {
        return $this->queue ??= new DeliveryQueue($this->modx);
    }

    private function getCrosspostQueue(): CrosspostQueue
    {
        return $this->crossposts ??= new CrosspostQueue($this->modx);
    }

    private function getMastodonClient(): MastodonClient
    {
        return $this->mastodonClient ??= new MastodonClient($this->modx);
    }

    private function getSecretBox(): SecretBox
    {
        return $this->secretBox ??= new SecretBox($this->modx);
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
            $remote = $this->getDelivery()->fetchActor($followerUri, $actor);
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
            $result = $this->getDelivery()->deliverToInboxFor($inbox, $followerUri, $accept, $actor);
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
     * Federate an Undo(Follow) for a follower the manager unapproved: the
     * remote must actually stop following (and drop its approval state), so
     * the manager row change alone is not enough. The Follow is reconstructed
     * exactly as in acceptFollower() — the original was never stored, and
     * Mastodon matches on actor/object. Failures are logged and returned,
     * never thrown, so the manager save keeps succeeding.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function undoFollower(Follower $follower, Actor $actor): array
    {
        return $this->notifyFollowerRemoval($follower, $actor, 'Undo');
    }

    /**
     * Federate a Reject(Follow) for a still-pending follower the manager
     * deleted: the remote clears its "follow requested" state instead of
     * waiting on an Accept forever. Same reconstruction and failure
     * tolerance as acceptFollower().
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function rejectFollower(Follower $follower, Actor $actor): array
    {
        return $this->notifyFollowerRemoval($follower, $actor, 'Reject');
    }

    /**
     * The shared delivery of undoFollower() and rejectFollower(): fetch the
     * remote actor signed, resolve its current inbox, deliver the activity.
     * The id continues the #accepts/followers family — the activity type
     * pluralized over the follower the md5 hash pins. The embedded Follow
     * carries no id, the same reconstruction the Accept path sends. Every
     * failure warns and returns; the local row change must not depend on
     * the remote.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    private function notifyFollowerRemoval(Follower $follower, Actor $actor, string $type): array
    {
        $followerUri = (string)$follower->get('user');
        $owner = $this->ownerUri($actor);
        $verb = $type === 'Undo' ? 'undos' : 'rejects';
        $reason = $type === 'Undo' ? 'the unapproval' : 'the follow-request removal';
        $activity = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#' . $verb . '/followers/' . md5($followerUri),
            'type' => $type,
            'actor' => $owner,
            'object' => [
                'type' => 'Follow',
                'actor' => $followerUri,
                'object' => $owner,
            ],
            'to' => [$followerUri],
        ];

        try {
            $remote = $this->getDelivery()->fetchActor($followerUri, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to fetch the remote actor {$followerUri} for {$reason}: " . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => 'fetch failed: ' . $e->getMessage()];
        }
        if ($remote === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$followerUri} could not be fetched for {$reason}, {$type} not sent.");
            return ['ok' => false, 'status' => null, 'error' => 'remote actor unfetchable'];
        }
        $inbox = $remote['inbox'] ?? null;
        if (!is_string($inbox) || $inbox === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: remote actor {$followerUri} exposes no inbox, {$type} not sent.");
            return ['ok' => false, 'status' => null, 'error' => 'remote actor exposes no inbox'];
        }
        try {
            $result = $this->getDelivery()->deliverToInboxFor($inbox, $followerUri, $activity, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to send the {$type} to {$inbox}: " . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
        }
        if (empty($result['ok'])) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: {$type} for {$followerUri} was not accepted by {$inbox}: " . ($result['error'] ?? 'unknown error'));
        }
        return $result;
    }

    /**
     * Soft-delete an actor: stamp deletedon and federate one signed
     * Delete{Actor} to the approved followers. The row survives (the private
     * key is still needed for queued retries, and remotes fetch the public
     * key to verify the Delete signature); purgeDeletedActors() removes it
     * once the queue has no open rows left.
     *
     * An actor that is already soft-deleted is not federated again: the
     * manager delete is idempotent, and the first Delete carries a stable id.
     * Reversibility: clear deletedon before the purge to restore the actor.
     *
     * @return array{ok: bool, queued: int, sent: int, failed: int, error: string|null, already_deleted?: bool}
     */
    public function deleteActor(Actor $actor): array
    {
        if ($actor->isDeleted()) {
            return ['ok' => true, 'queued' => 0, 'sent' => 0, 'failed' => 0, 'error' => null, 'already_deleted' => true];
        }
        $actor->set('deletedon', time());
        if (!$actor->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to mark actor ' . $actor->get('id') . ' as deleted.');
            return ['ok' => false, 'queued' => 0, 'sent' => 0, 'failed' => 0, 'error' => 'save_failed'];
        }
        return $this->federateActorDeletion($actor);
    }

    /**
     * The one Delete{Actor} document: actor and object are the owner URI, the
     * followers collection is the audience and the Public URI is cc'd. The id
     * is pinned to the owner so a retried or repeated send keeps the same id.
     */
    public function actorDeletionActivity(Actor $actor): array
    {
        $owner = $this->ownerUri($actor);
        return [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#deletes/actor/' . md5($owner),
            'type' => 'Delete',
            'actor' => $owner,
            'object' => $owner,
            'to' => [$owner . '/followers'],
            'cc' => [ActivityBuilder::PUBLIC_AUDIENCE],
        ];
    }

    /**
     * Enqueue the Delete for every approved follower inbox and drain the
     * fresh rows inside ACTOR_DELETE_BUDGET. The queue is the only outbound
     * path; a pre-install site (or a queue write failure) falls back to the
     * direct send so the deletion still reaches its followers.
     *
     * @return array{ok: bool, queued: int, sent: int, failed: int, error: string|null}
     */
    public function federateActorDeletion(Actor $actor): array
    {
        return $this->federateToApprovedFollowers($actor, $this->actorDeletionActivity($actor), 'the actor deletion');
    }

    /**
     * The one Update{Person} document of an actor document change (a rename
     * or a profile edit): actor and object are the owner URI and the actor
     * document (with alsoKnownAs carrying any retired URIs). The id is pinned
     * to the owner so a retried send keeps the same id.
     */
    public function actorUpdateActivity(Actor $actor): array
    {
        $owner = $this->ownerUri($actor);
        return [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#updates/actor/' . md5($owner),
            'type' => 'Update',
            'actor' => $owner,
            'object' => $this->getActorDocument()->build($actor),
            'to' => [$owner . '/followers'],
            'cc' => [ActivityBuilder::PUBLIC_AUDIENCE],
        ];
    }

    /**
     * Federate the Update{Person} of a rename or a profile edit to the
     * approved followers: the same queue-then-drain path as the deletion (and
     * the same direct-send fallback), because a peer must learn the new
     * document and keyId.
     *
     * @return array{ok: bool, queued: int, sent: int, failed: int, error: string|null}
     */
    public function federateActorUpdate(Actor $actor): array
    {
        return $this->federateToApprovedFollowers($actor, $this->actorUpdateActivity($actor), 'the actor update');
    }

    /**
     * Federate the Update{Person} of an ordinary profile edit when the save
     * changed one of the document fields; a no-op save sends nothing. A
     * failed delivery keeps the saved row and is logged — the queued rows are
     * retried by cli/deliver.php.
     */
    public function federateProfileChange(Actor $actor, array $before): void
    {
        if (!ActorDocument::fieldsChanged($before, $actor->toArray('', true))) {
            return;
        }
        $federation = $this->federateActorUpdate($actor);
        if (!empty($federation['failed'])) {
            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                'ActivityPub: ' . (int)$federation['failed'] . ' Update(s) of the edited actor ' . $actor->get('id')
                . ' failed; the queued rows are retried by cli/deliver.php.'
            );
        }
    }

    /**
     * The shared fanout of the actor-level activities: build the approved
     * follower inbox targets, enqueue the document and drain the fresh rows
     * inside ACTOR_DELETE_BUDGET. The queue is the only outbound path; a
     * pre-install site (or a queue write failure) falls back to the direct
     * send so the activity still reaches the followers.
     *
     * @return array{ok: bool, queued: int, sent: int, failed: int, error: string|null}
     */
    private function federateToApprovedFollowers(Actor $actor, array $doc, string $reason): array
    {
        $summary = ['ok' => true, 'queued' => 0, 'sent' => 0, 'failed' => 0, 'error' => null];
        $targets = $this->followerInboxTargets($actor);
        if ($targets === []) {
            return $summary;
        }

        $queue = null;
        try {
            $queue = $this->getQueue();
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: the delivery queue is unavailable for {$reason}: " . $e->getMessage());
        }
        if ($queue !== null && $queue->isInstalled()) {
            try {
                $rows = $queue->enqueueWithIds((int)$actor->get('id'), $doc, $targets);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to enqueue {$reason}: " . $e->getMessage());
                $rows = null;
            }
            if (is_array($rows)) {
                $summary['queued'] = count($rows);
                if ($rows === []) {
                    return $summary;
                }
                $deadline = microtime(true) + self::ACTOR_DELETE_BUDGET;
                $outcomes = $queue->drain(
                    count($rows),
                    $deadline,
                    fn (array $row): array => $this->getDelivery()->sendQueuedRow($row, $deadline),
                    array_keys($rows)
                );
                foreach ($outcomes as $outcome) {
                    if (!empty($outcome['ok'])) {
                        $summary['sent']++;
                    } else {
                        $summary['failed']++;
                    }
                }
                $summary['ok'] = $summary['failed'] === 0;
                $summary['error'] = $summary['ok'] ? null : 'delivery_failed';
                return $summary;
            }
        }

        // pre-install or a queue write failure: send directly
        foreach ($targets as $inbox => $recipient) {
            try {
                $result = $this->getDelivery()->deliverToInboxFor($inbox, $recipient, $doc, $actor);
            } catch (Throwable $e) {
                $result = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (!empty($result['ok'])) {
                $summary['sent']++;
            } else {
                $summary['failed']++;
            }
        }
        $summary['ok'] = $summary['failed'] === 0;
        $summary['error'] = $summary['ok'] ? null : 'delivery_failed';
        return $summary;
    }

    /**
     * Rename an actor's username without changing its identity: same actor
     * row, same key, same followers. The old username is retired into
     * ap_actor_alias (it stays resolvable and no other actor can ever take
     * it), the actor row keeps the new one, and one Update{Person} goes to
     * the approved followers so peers refetch the document and the new keyId.
     *
     * An actor may reclaim a name it retired itself: when $new is an own
     * alias row, that row is deleted first. An alias equal to the live
     * username is redundant and would violate the "a retired name never
     * shadows a live one" rule, while the previous name takes its place in
     * the alias table. The exemption covers own aliases only — a live name
     * of another actor stays taken.
     *
     * States, in order — the alias is written BEFORE the actor row, so a
     * failed actor save can never lose the old name; when the actor save
     * fails the fresh alias row is removed again, the reclaimed alias is
     * recreated and the in-memory row is restored, leaving exactly the
     * pre-call state:
     *
     *   invalid_username -> unchanged -> taken
     *     -> [delete reclaimed alias] -> [alias insert] -> [actor save]
     *
     * A soft-deleted actor is refused before anything is written (a
     * pending-deletion actor publishes nothing new).
     * A failed release returns save_failed with nothing written; a failed
     * alias insert returns save_failed with the reclaimed alias restored; a
     * failed actor save returns save_failed with the fresh alias removed.
     * A delivery failure is reported in the summary (the rename itself is
     * kept): the queued rows are retried by cli/deliver.php.
     *
     * @return array{ok: bool, error: string|null, alias: string|null, username: string|null, owner: string|null, queued: int, sent: int, failed: int}
     */
    public function renameActor(Actor $actor, string $username): array
    {
        $summary = [
            'ok' => false,
            'error' => null,
            'alias' => null,
            'username' => null,
            'owner' => null,
            'queued' => 0,
            'sent' => 0,
            'failed' => 0,
        ];
        $new = trim($username);
        if ($new === '' || strlen($new) > self::USERNAME_MAX_LENGTH || !preg_match(self::USERNAME_PATTERN, $new)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the rename of actor " . $actor->get('id') . " to '" . $username . "': only [a-z0-9-] up to " . self::USERNAME_MAX_LENGTH . ' characters are allowed.');
            $summary['error'] = 'invalid_username';
            return $summary;
        }
        if ($actor->isDeleted()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: actor ' . $actor->get('id') . ' is soft-deleted, the rename is refused.');
            $summary['error'] = 'deleted';
            return $summary;
        }
        $actorId = (int)$actor->get('id');
        $old = (string)$actor->get('username');
        if (strcasecmp($old, $new) === 0) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: actor " . $actor->get('id') . " already uses the username '{$old}', nothing renamed.");
            $summary['error'] = 'unchanged';
            return $summary;
        }
        if (!$this->actorAliasReady()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ap_actor_alias table does not exist yet, the rename is refused (run the package upgrade first).');
            $summary['error'] = 'not_ready';
            return $summary;
        }
        if ($this->usernameTaken($new, $actorId)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the rename of actor " . $actor->get('id') . " to '{$new}': the name is claimed by an actor or a retired username.");
            $summary['error'] = 'taken';
            return $summary;
        }
        if ($old === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: actor " . $actor->get('id') . ' carries no username to retire, the rename is refused.');
            $summary['error'] = 'unchanged';
            return $summary;
        }

        $reclaimed = $this->getDirectory()->aliasOwnedBy($new, $actorId);
        if ($reclaimed instanceof ActorAlias && !$reclaimed->remove()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to release the retired username '{$new}' of actor {$actorId} for the reclaim, the rename is aborted.");
            $summary['error'] = 'save_failed';
            return $summary;
        }

        $alias = $this->modx->newObject(ActorAlias::class);
        $alias->set('actor', $actorId);
        $alias->set('username', $old);
        $alias->set('createdon', time());
        if (!$alias->save()) {
            if ($reclaimed instanceof ActorAlias) {
                $this->restoreAlias($actorId, $new);
            }
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to retire the username '{$old}' of actor " . $actor->get('id') . ', the rename is aborted.');
            $summary['error'] = 'save_failed';
            return $summary;
        }

        $actor->set('username', $new);
        if (!$actor->save()) {
            $alias->remove();
            if ($reclaimed instanceof ActorAlias) {
                $this->restoreAlias($actorId, $new);
            }
            $actor->set('username', $old);
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to save the new username '{$new}' of actor " . $actor->get('id') . ', the retired alias was rolled back.');
            $summary['error'] = 'save_failed';
            return $summary;
        }

        $this->forgetActorCache($old, $new);
        $federation = $this->federateActorUpdate($actor);
        if (!empty($federation['failed'])) {
            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                'ActivityPub: ' . (int)$federation['failed'] . ' Update(s) of the renamed actor ' . $actor->get('id')
                . ' failed; the queued rows are retried by cli/deliver.php.'
            );
        }

        return [
            'ok' => true,
            'error' => null,
            'alias' => $old,
            'username' => $new,
            'owner' => $this->ownerUri($actor),
            'queued' => (int)$federation['queued'],
            'sent' => (int)$federation['sent'],
            'failed' => (int)$federation['failed'],
        ];
    }

    /**
     * Recreate a retired-username row after a failed reclaim, so the actor
     * keeps owning its former name. Best effort: the caller reports
     * save_failed either way, and a failure here only loses the reservation.
     */
    private function restoreAlias(int $actorId, string $username): void
    {
        $alias = $this->modx->newObject(ActorAlias::class);
        $alias->set('actor', $actorId);
        $alias->set('username', $username);
        $alias->set('createdon', time());
        if (!$alias->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to restore the retired username '{$username}' of actor {$actorId}; the former name stays unreserved.");
        }
    }

    /**
     * Drop the cached actor documents of the retired and the new owner URI.
     * The cache holds remote documents under actors/{md5(uri)}; a local
     * document can land there when the site fetches itself (a signed fetch
     * of the own actor), and a stale copy would advertise the old keyId.
     */
    private function forgetActorCache(string ...$usernames): void
    {
        if ($this->modx->cacheManager === null) {
            return;
        }
        foreach ($usernames as $username) {
            try {
                $this->modx->cacheManager->delete(
                    'actors/' . md5(self::ownerUriFor($this->modx, $username)),
                    [xPDO::OPT_CACHE_KEY => 'activitypub']
                );
            } catch (Throwable) {
                // a broken cache must never fail the rename
            }
        }
    }

    /**
     * Purge the soft-deleted actors whose Delete has no open queue row left.
     * A pending or sending row means the Delete may still go out, so the row
     * and its key stay; sent and dead rows do not block (a dead row can never
     * succeed and the Delete was attempted). Followers and outbox rows
     * cascade, the same cleanup the old hard delete performed.
     *
     * ap_actor_alias rows are deliberately NOT removed: a retired username
     * stays reserved after its actor is gone, so no new actor can take it
     * (anti-impersonation). Its alias URI then resolves to nothing (the owning
     * actor is gone) while usernameTaken() keeps answering true.
     *
     * @return int the number of purged actors
     */
    public function purgeDeletedActors(): int
    {
        if (!$this->actorSoftDeleteReady()) {
            return 0;
        }
        $purged = 0;
        try {
            $c = $this->modx->newQuery(Actor::class);
            $c->where(['deletedon:IS NOT' => null]);
            $actors = $this->modx->getIterator(Actor::class, $c);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to read the soft-deleted actors for the purge: ' . $e->getMessage());
            return 0;
        }
        foreach ($actors as $actor) {
            if (!$actor instanceof Actor || !$actor->isDeleted()) {
                continue;
            }
            $id = (int)$actor->get('id');
            $userId = (int)$actor->get('user');
            if ($this->hasOpenDeliveries($id)) {
                continue;
            }
            if ($this->modx->removeCollection(Follower::class, ['actor' => $id]) === false) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to remove the followers of actor {$id} for the purge.");
            }
            if ($this->modx->removeCollection(Activity::class, ['actor' => $id]) === false) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to remove the outbox rows of actor {$id} for the purge.");
            }
            if (!$actor->remove()) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to purge soft-deleted actor {$id}.");
                continue;
            }
            (new Notifications($this->modx))->deleteForActor($id);
            Permissions::syncActorMembership($this->modx, $userId, false);
            $purged++;
        }
        if ($purged > 0) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: purged {$purged} soft-deleted actor(s).");
        }
        return $purged;
    }

    /**
     * Is an outbound delivery of the actor still open (pending or sending)?
     * Dead and sent rows do not block the purge.
     */
    private function hasOpenDeliveries(int $actorId): bool
    {
        if (!$this->tableExists(DeliveryRow::class)) {
            return false;
        }
        foreach (self::BLOCKING_DELIVERY_STATUSES as $status) {
            if ($this->modx->getCount(DeliveryRow::class, ['actor' => $actorId, 'status' => $status]) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The inbox targets of the actor's approved followers: the shared inbox
     * wins over the personal one, blocked hosts are skipped and a follower
     * whose actor document cannot be fetched is skipped (the Delete is best
     * effort; the queued rows are retried by the cron worker).
     *
     * @return array<string, string> inbox => follower URI
     */
    private function followerInboxTargets(Actor $actor): array
    {
        $targets = [];
        $blocklist = new Blocklist($this->modx);
        try {
            $followers = $this->modx->getIterator(Follower::class, ['actor' => (int)$actor->get('id'), 'approved' => 1]);
            foreach ($followers as $follower) {
                $uri = (string)$follower->get('user');
                if ($uri === '') {
                    continue;
                }
                if ($blocklist->isBlocked($uri)) {
                    $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: skipping the Delete to blocked follower ' . $uri . '.');
                    continue;
                }
                $remote = $this->getDelivery()->fetchActor($uri, $actor);
                if ($remote === null) {
                    $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: remote follower ' . $uri . ' could not be fetched, the Delete is not sent.');
                    continue;
                }
                $inbox = $remote['endpoints']['sharedInbox'] ?? $remote['inbox'] ?? null;
                if (!is_string($inbox) || $inbox === '') {
                    $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: remote follower ' . $uri . ' exposes no inbox, the Delete is not sent.');
                    continue;
                }
                if ($blocklist->isBlocked($inbox)) {
                    $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: skipping the Delete to blocked inbox ' . $inbox . '.');
                    continue;
                }
                $targets[$inbox] ??= $uri;
            }
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to read the followers for the actor deletion: ' . $e->getMessage());
        }
        return $targets;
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
                $inbox = $this->outboundInbox($remoteActorUri, $actor);
                if ($inbox === '') {
                    return ['ok' => false, 'status' => null, 'error' => 'remote_unreachable'];
                }
                $result = $this->getDelivery()->deliverToInboxFor($inbox, $remoteActorUri, $doc, $actor);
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
     * The fetch is signed with $signer's local key.
     */
    private function outboundInbox(string $remoteActorUri, ?Actor $signer = null): string
    {
        $remote = $this->getDelivery()->fetchActor($remoteActorUri, $signer);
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
     * implementation of the placeholder rule behind followersAudience(), so
     * no branch can reintroduce the bogus followers URL. audienceFor() and
     * the readers share the same rule through Audience::addressingForLevel().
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
     * The to/cc addressing and the public flag of an audience level. The
     * mapping itself is Audience::addressingForLevel(), shared with the
     * served documents; createActivityRow() is the only row writer, so no
     * branch can disagree with what a reader renders.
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
        $placeholder = $this->isPlaceholderBase();
        if ($placeholder) {
            $this->warnPlaceholderBase();
        }
        return Audience::addressingForLevel($level, $owner, $placeholder);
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
     * A soft-deleted actor resolves to null: the publish plugin then skips
     * the resource instead of federating under a removed identity. The
     * author_with_fallback mode does not fall back when the author HAS an
     * actor that is soft-deleted — a deliberate removal must not be turned
     * into publication under the site actor.
     *
     * The shared resolution of the publish plugin and the backfill engine, so
     * a backfilled post is attributed exactly like a published one.
     *
     * @param int $createdBy the id of the user that created the resource
     */
    public function resolveActor(int $createdBy): ?Actor
    {
        $attribution = $this->getAttribution();
        if ($attribution === self::ATTRIBUTION_SITE) {
            return $this->activeActor($this->ensureSiteActor());
        }

        // ownership follows the resource creator, not the last editor
        $author = $this->modx->getObject(modUser::class, ['id' => $createdBy]);
        $authorActor = $author ? $this->activeActor($this->ensureUserActor($author)) : null;
        if ($authorActor !== null) {
            return $authorActor;
        }
        if ($attribution === self::ATTRIBUTION_AUTHOR_WITH_FALLBACK) {
            // a soft-deleted author actor is not a missing one: no fallback
            if ($author && $this->userHasDeletedActor($author)) {
                return null;
            }
            return $this->activeActor($this->ensureSiteActor());
        }
        return null;
    }

    private function activeActor(?Actor $actor): ?Actor
    {
        return $actor instanceof Actor && !$actor->isDeleted() ? $actor : null;
    }

    /**
     * Does the user own a soft-deleted actor? Distinguishes "the author has no
     * actor yet" (fall back) from "the author's actor was removed" (skip).
     */
    private function userHasDeletedActor(modUser $user): bool
    {
        if (!$this->actorSoftDeleteReady()) {
            return false;
        }
        $actor = $this->modx->getObject(Actor::class, ['user' => (int)$user->get('id')]);
        return $actor instanceof Actor && $actor->isDeleted();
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
     * @param int $statusId the owning ap_status id, 0 for a resource row
     * @return Activity|null the saved row, null when the save failed
     */
    public function createActivityRow(
        int $resourceId,
        Actor $actor,
        string $action = ActivityBuilder::ACTION_CREATE,
        string $type = ActivityBuilder::OBJECT_TYPE,
        string $audience = self::AUDIENCE_PUBLIC,
        ?string $contentHash = null,
        int $statusId = 0,
        ?string $ownerUri = null
    ): ?Activity {
        if (!self::singleTarget($resourceId, $statusId)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: refusing the {$action} activity of resource {$resourceId} / status {$statusId}: exactly one target must be set.");
            return null;
        }
        $audienceOwner = $ownerUri !== null && $ownerUri !== '' ? $ownerUri : $this->ownerUri($actor);
        $addressing = $this->audienceFor($audience, $audienceOwner);
        $approval = new OutboundApproval($this->modx);
        $held = $approval->enabled()
            && in_array($action, [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE], true);
        if ($approval->enabled() && !$approval->isReady()) {
            // fail closed: without the columns nothing could be held or reviewed
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: refusing the {$action} activity of resource {$resourceId} / status {$statusId}: outbound approval is on but its schema is missing.");
            return null;
        }
        if ($approval->enabled() && $action === ActivityBuilder::ACTION_DELETE) {
            // a retraction supersedes whatever was still waiting for review
            foreach ($approval->pendingRows($resourceId, $statusId, (int)$actor->get('id')) as $pending) {
                if (!$pending->remove()) {
                    $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to drop the pending activity ' . $pending->get('id') . ' of a retracted post.');
                }
            }
        }
        if ($held && ($pending = $approval->pendingRow($resourceId, $statusId, (int)$actor->get('id'))) !== null) {
            // one pending row per post: a new edit refreshes the snapshot the
            // moderator reviews instead of stacking an Update behind a
            // Create nobody has approved yet
            $pending->set('public', $addressing['public']);
            $pending->set('to', json_encode($addressing['to']));
            $pending->set('cc', json_encode($addressing['cc']));
            $pending->set('contenthash', $contentHash);
            // the snapshot reads the stored addressing: save it first
            if (!$pending->save()) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to refresh the pending activity ' . $pending->get('id') . '.');
                return null;
            }
            return $this->freezeSnapshot($pending, $actor, $audience, $audienceOwner) ? $pending : null;
        }
        $activity = $this->modx->newObject(Activity::class);
        $activity->set('action', $action);
        $activity->set('type', $type);
        $activity->set('resource', $resourceId);
        $activity->set('status', $statusId > 0 ? $statusId : null);
        $activity->set('actor', $actor->get('id'));
        $activity->set('sensitive', 0);
        $activity->set('public', $addressing['public']);
        $activity->set('createdon', time());
        $activity->set('to', json_encode($addressing['to']));
        $activity->set('cc', json_encode($addressing['cc']));
        $activity->set('contenthash', $contentHash);
        if ($approval->enabled()) {
            $activity->set('approved', $held ? 0 : 1);
        }
        if (!$activity->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the ' . $action . ' activity for ' . ($statusId > 0 ? 'status ' . $statusId : 'resource ' . $resourceId) . '.');
            return null;
        }
        if ($held && !$this->freezeSnapshot($activity, $actor, $audience, $audienceOwner)) {
            // a held row without its snapshot could never be reviewed
            $activity->remove();
            return null;
        }

        return $activity;
    }

    /**
     * Build the snapshot of a post as it is now: the activity document a
     * delivery would send, the audience level and the cross-post fields.
     * The reply/like/share collections are left out (their counts are live
     * and overlaid when the snapshot is served), so the snapshot only
     * changes when the post does.
     *
     * @return array{activity: array, audience: string, crosspost: array|null}
     */
    public function buildSnapshot(Activity $activity, Actor $actor, ?string $audience = null, ?string $ownerUri = null): array
    {
        $owner = $ownerUri !== null && $ownerUri !== '' ? $ownerUri : $this->ownerUri($actor);
        $doc = (new ActivityBuilder($this->modx))->buildLiveActivity($activity, $owner);
        foreach (['replies', 'likes', 'shares'] as $collection) {
            unset($doc['object'][$collection]);
        }
        if ($audience === null || !in_array($audience, self::AUDIENCES, true)) {
            // the audience the author chose now, not the approved ceiling
            $audience = (new Audience($this->modx, true))->effectiveAudience($activity);
        }
        $kind = (int)$activity->get('status') > 0 ? CrosspostQueue::KIND_STATUS : CrosspostQueue::KIND_RESOURCE;
        $target = $kind === CrosspostQueue::KIND_STATUS ? (int)$activity->get('status') : (int)$activity->get('resource');
        return [
            'activity' => $doc,
            'audience' => $audience,
            'crosspost' => $this->crosspostPayload(['kind' => $kind, 'target' => $target, 'actor' => (int)$actor->get('id')]),
        ];
    }

    /** Store a fresh snapshot on a held row; false when it cannot be saved. */
    private function freezeSnapshot(Activity $activity, Actor $actor, string $audience, string $ownerUri): bool
    {
        try {
            $activity->set('snapshot', OutboundApproval::encode($this->buildSnapshot($activity, $actor, $audience, $ownerUri)));
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to snapshot the activity ' . $activity->get('id') . ' for review: ' . $e->getMessage());
            return false;
        }
        if (!$activity->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to save the review snapshot of activity ' . $activity->get('id') . '.');
            return false;
        }
        return true;
    }

    /**
     * Approve a post row for federation. $hash is the fingerprint of the
     * snapshot the moderator reviewed (approvalPreview()); a mismatch means
     * the post changed since, and nothing is approved. A pending row is
     * delivered and cross-posted on approval; a row written before approval
     * mode (already federated) is only frozen, so it can be served again.
     *
     * @return string|null null on success, otherwise the failure reason:
     *         not_found, not_held, schema, retracted, changed or save_failed
     */
    public function approveActivity(int $activityId, string $hash): ?string
    {
        $approval = new OutboundApproval($this->modx);
        if (!$approval->isReady()) {
            return 'schema';
        }
        $activity = $this->modx->getObject(Activity::class, ['id' => $activityId]);
        if (!$activity instanceof Activity) {
            return 'not_found';
        }
        if (!OutboundApproval::gated($activity)) {
            return 'not_held';
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => (int)$activity->get('actor')]);
        if (!$actor instanceof Actor || $actor->get('deletedon')) {
            return 'not_found';
        }
        if ($this->postRetracted($activity)) {
            return 'retracted';
        }
        $wasPending = !OutboundApproval::isApproved($activity);
        $preview = $this->approvalPreview($activity, $actor);
        if ($preview === null || !hash_equals($preview['hash'], $hash)) {
            return 'changed';
        }
        $activity->set('snapshot', $preview['encoded']);
        $activity->set('approved', 1);
        if (!$activity->save()) {
            return 'save_failed';
        }
        if ($wasPending) {
            $this->publishActivity($activity, $actor);
        }
        return null;
    }

    /**
     * Reject a pending post row: it is removed and never federates. An
     * approved row cannot be rejected (unpublish or delete the post to
     * retract it).
     *
     * @return string|null null on success, otherwise not_found, not_held or save_failed
     */
    public function rejectActivity(int $activityId): ?string
    {
        $activity = $this->modx->getObject(Activity::class, ['id' => $activityId]);
        if (!$activity instanceof Activity) {
            return 'not_found';
        }
        if (!OutboundApproval::gated($activity) || OutboundApproval::isApproved($activity)) {
            return 'not_held';
        }
        return $activity->remove() ? null : 'save_failed';
    }

    /**
     * What a moderator reviews for a post row: the stored snapshot of a
     * pending row, or (for a row written before approval mode, which has
     * none) the snapshot the approval would freeze now. The hash is what
     * approveActivity() must be given back.
     *
     * @return array{snapshot: array, encoded: string, hash: string, stored: bool}|null
     */
    public function approvalPreview(Activity $activity, ?Actor $actor = null): ?array
    {
        $stored = $activity->get('snapshot');
        if (OutboundApproval::decode($stored) !== null) {
            $encoded = (string)$stored;
            return ['snapshot' => OutboundApproval::decode($encoded), 'encoded' => $encoded, 'hash' => OutboundApproval::hash($encoded), 'stored' => true];
        }
        $actor ??= $this->modx->getObject(Actor::class, ['id' => (int)$activity->get('actor')]);
        if (!$actor instanceof Actor || !OutboundApproval::gated($activity)) {
            return null;
        }
        try {
            $snapshot = $this->buildSnapshot($activity, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to preview activity ' . $activity->get('id') . ': ' . $e->getMessage());
            return null;
        }
        $encoded = OutboundApproval::encode($snapshot);
        return ['snapshot' => $snapshot, 'encoded' => $encoded, 'hash' => OutboundApproval::hash($encoded), 'stored' => false];
    }

    /** Is the post of a row retracted: a newer Delete, a gone resource or status? */
    private function postRetracted(Activity $activity): bool
    {
        $statusId = (int)$activity->get('status');
        $resourceId = (int)$activity->get('resource');
        $criteria = $statusId > 0 ? ['status' => $statusId] : ['resource' => $resourceId];
        $criteria['actor'] = (int)$activity->get('actor');
        $newest = null;
        foreach ($this->modx->getIterator(Activity::class, $criteria) as $row) {
            if (in_array((string)$row->get('action'), [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::ACTION_DELETE], true)
                && ($newest === null || (int)$row->get('id') > (int)$newest->get('id'))) {
                $newest = $row;
            }
        }
        if ($newest !== null && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
            return true;
        }
        if ($statusId > 0) {
            return !$this->modx->getObject(Status::class, ['id' => $statusId]) instanceof Status;
        }
        $resource = $this->modx->getObject(modResource::class, ['id' => $resourceId]);
        return !$resource instanceof modResource || !$resource->get('published') || $resource->get('deleted');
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
     * Create a standalone status and its Create activity, then enqueue the
     * delivery of the saved row. $ownerUri is the calling actor's owner URI
     * (the caller resolves the actor; this service trusts the explicit
     * actor id). Validation and the pre-upgrade table pre-flight refuse
     * without writing anything.
     */
    public function createStatus(int $actorId, string $ownerUri, string $content, string $audience, array $attachments = []): ?Status
    {
        if (!$this->statusTableReady()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ap_status table does not exist yet, the status is not created.');
            return null;
        }
        $attachments = StatusAttachments::normalize($attachments);
        if ($attachments === false) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the new status of actor {$actorId}: invalid attachments.");
            return null;
        }
        if (($error = StatusContent::validate($content, $attachments)) !== null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the new status of actor {$actorId}: {$error}.");
            return null;
        }
        if (!in_array($audience, self::AUDIENCES, true)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the new status of actor {$actorId}: unknown audience '{$audience}'.");
            return null;
        }
        $actor = $this->activeActorForId($actorId);
        if ($actor === null) {
            return null;
        }

        $status = $this->modx->newObject(Status::class);
        $status->set('actor', $actorId);
        $status->set('content', $content);
        $status->set('attachments', StatusAttachments::encode($attachments));
        $status->set('audience', $audience);
        $status->set('createdon', time());
        if (!$status->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: failed to save the new status of actor {$actorId}.");
            return null;
        }
        $statusId = (int)$status->get('id');

        $activity = $this->createActivityRow(
            0,
            $actor,
            ActivityBuilder::ACTION_CREATE,
            ActivityBuilder::OBJECT_TYPE,
            $audience,
            StatusContent::hash($content, $audience, $attachments),
            $statusId,
            $ownerUri
        );
        if ($activity === null) {
            // no activity means the status can never be served: undo the row
            $status->remove();
            return null;
        }
        $this->publishActivity($activity, $actor);
        return $status;
    }

    /**
     * Update a status row and federate an Update only when content, audience
     * or attachments changed. The live ap_status row is always authoritative
     * for the effective audience, while the row written here stores the
     * addressing of THIS change; a deleted status is not resurrected.
     * $ownerUri as createStatus().
     */
    public function updateStatus(
        int $actorId,
        string $ownerUri,
        int $statusId,
        string $content,
        string $audience,
        ?array $attachments = null
    ): ?Status
    {
        if (!$this->statusTableReady()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ap_status table does not exist yet, the status is not updated.');
            return null;
        }
        if ($attachments !== null) {
            $attachments = StatusAttachments::normalize($attachments);
            if ($attachments === false) {
                $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the status {$statusId} update: invalid attachments.");
                return null;
            }
        }
        if (!in_array($audience, self::AUDIENCES, true)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the status {$statusId} update: unknown audience '{$audience}'.");
            return null;
        }
        $actor = $this->activeActorForId($actorId);
        if ($actor === null) {
            return null;
        }
        $status = $this->modx->getObject(Status::class, ['id' => $statusId, 'actor' => $actorId]);
        if (!$status instanceof Status) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: status {$statusId} does not belong to actor {$actorId}, the update is refused.");
            return null;
        }
        if ($this->statusDeleted($statusId, $actorId)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: status {$statusId} is deleted, the update is refused.");
            return null;
        }

        $currentAttachments = StatusAttachments::fromStored($status->get('attachments'));
        $nextAttachments = $attachments ?? $currentAttachments;
        if (($error = StatusContent::validate($content, $nextAttachments)) !== null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: refusing the status {$statusId} update: {$error}.");
            return null;
        }
        $changed = StatusContent::hash(
            (string)$status->get('content'),
            (string)$status->get('audience'),
            $currentAttachments
        ) !== StatusContent::hash($content, $audience, $nextAttachments);
        $status->set('content', $content);
        if ($attachments !== null) {
            $status->set('attachments', StatusAttachments::encode($attachments));
        }
        $status->set('audience', $audience);
        $status->set('editedon', time());
        if (!$status->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: failed to save the updated status {$statusId}.");
            return null;
        }
        if (!$changed) {
            // same bytes and audience: the live object already renders them
            return $status;
        }

        $activity = $this->createActivityRow(
            0,
            $actor,
            ActivityBuilder::ACTION_UPDATE,
            ActivityBuilder::OBJECT_TYPE,
            $audience,
            StatusContent::hash($content, $audience, $nextAttachments),
            $statusId,
            $ownerUri
        );
        if ($activity !== null) {
            $this->publishActivity($activity, $actor);
        }
        return $status;
    }

    /**
     * Retract a status with one Delete/Tombstone row and its delivery. The
     * status row survives so the canonical Create id still resolves to the
     * tombstone (the resource path's Delete behaviour). A repeated delete
     * writes and delivers nothing: the newest row is already the Delete.
     */
    public function deleteStatus(int $actorId, string $ownerUri, int $statusId): ?Activity
    {
        if (!$this->statusTableReady()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ap_status table does not exist yet, the status is not deleted.');
            return null;
        }
        $actor = $this->activeActorForId($actorId);
        if ($actor === null) {
            return null;
        }
        $status = $this->modx->getObject(Status::class, ['id' => $statusId, 'actor' => $actorId]);
        if (!$status instanceof Status) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: status {$statusId} does not belong to actor {$actorId}, the delete is refused.");
            return null;
        }
        $newest = $this->newestStatusRow($statusId, $actorId);
        if ($newest !== null && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
            return $newest;
        }

        $activity = $this->createActivityRow(
            0,
            $actor,
            ActivityBuilder::ACTION_DELETE,
            ActivityBuilder::TOMBSTONE_TYPE,
            self::AUDIENCE_PUBLIC,
            null,
            $statusId,
            $ownerUri
        );
        if ($activity === null) {
            return null;
        }
        $this->publishActivity($activity, $actor);
        return $activity;
    }

    /**
     * The active actor of an explicit id, or null with one warning. A
     * soft-deleted actor publishes nothing new.
     */
    private function activeActorForId(int $actorId): ?Actor
    {
        $actor = $actorId > 0 ? $this->modx->getObject(Actor::class, ['id' => $actorId]) : null;
        if (!$actor instanceof Actor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: actor {$actorId} does not exist, the status change is refused.");
            return null;
        }
        if ($actor->isDeleted()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: actor {$actorId} is soft-deleted, the status change is refused.");
            return null;
        }
        return $actor;
    }

    /** The newest Create/Update/Delete row of one status and actor, by id. */
    private function newestStatusRow(int $statusId, int $actorId): ?Activity
    {
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'status' => $statusId,
            'actor' => $actorId,
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE,
            ],
        ]);
        $c->sortby('id', 'DESC');
        $c->limit(1);
        foreach ($this->modx->getIterator(Activity::class, $c) as $row) {
            return $row;
        }
        return null;
    }

    /** Is the status retracted (its newest row is a Delete)? */
    public function statusDeleted(int $statusId, int $actorId): bool
    {
        $newest = $this->newestStatusRow($statusId, $actorId);
        return $newest !== null && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE;
    }
    /**
     * Federate a saved activity to the audience's inboxes: the shared
     * post-save delivery of the publish plugin, the backfill engine and the
     * status lifecycle.
     * A delivery failure is logged, it never breaks the caller.
     *
     * $crosspost is false for the backfill engine: historical posts are never
     * mirrored to a linked Mastodon account (no backfill).
     *
     * @return array [inboxUrl => ['ok' => bool, 'status' => int|null, 'error' => string|null]]
     */
    public function publishActivity(Activity $activity, Actor $actor, bool $crosspost = true): array
    {
        if (!(new OutboundApproval($this->modx))->publishable($activity)) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: the ' . $activity->get('action') . ' activity ' . $activity->get('id') . ' is waiting for outbound approval; nothing is federated yet.');
            return [];
        }
        try {
            $result = $this->deliverActivity($activity, $actor);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to deliver the ' . $activity->get('action') . ' activity for resource ' . $activity->get('resource') . ': ' . $e->getMessage());
            $result = [];
        }

        if ($crosspost) {
            try {
                $this->crosspostActivity($activity, $actor);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to queue the cross-post of the ' . $activity->get('action') . ' activity: ' . $e->getMessage());
            }
        }

        return $result;
    }

    /**
     * Mirror a published activity to the actor's linked account when the
     * owner opted in. A missing credential, an unlinked table, enabled=false
     * or an already-invalid token performs no work and writes no row.
     */
    private function crosspostActivity(Activity $activity, Actor $actor): void
    {
        if (!$this->crosspostQueueEnabled()) {
            return;
        }
        if ($this->crosspostCredential($actor) === null) {
            return;
        }
        $target = $this->crosspostTarget($activity);
        if ($target === null) {
            return;
        }
        $this->getCrosspostQueue()->enqueue($actor, $target['kind'], $target['target'], (string)$activity->get('action'));
        $this->processCrossposts(self::CROSSPOST_BATCH, self::CROSSPOST_BUDGET);
    }

    /**
     * The Mastodon copy of a local post: the status the cross-post queue
     * created on the actor's linked account, with what is needed to read it.
     * Null when the actor has no usable link (missing, invalidated token,
     * undecryptable secret) or the post was never cross-posted (or its copy
     * was deleted). A link with cross-posting switched off still counts: the
     * copy it made exists.
     *
     * @return array{host: string, token: string, id: string, url: string}|null
     */
    public function mastodonCopy(int $actorId, string $kind, int $target): ?array
    {
        if ($actorId <= 0 || $target <= 0 || !in_array($kind, [CrosspostQueue::KIND_RESOURCE, CrosspostQueue::KIND_STATUS], true)
            || !$this->crosspostQueueEnabled()) {
            return null;
        }
        try {
            $row = $this->getCrosspostQueue()->store()->findByTarget($actorId, CrosspostQueue::SERVICE_MASTODON, $kind, $target);
        } catch (Throwable) {
            return null;
        }
        $remoteId = is_array($row) ? trim((string)($row['remoteid'] ?? '')) : '';
        if ($remoteId === '' || ($row['action'] ?? '') === CrosspostQueue::ACTION_DELETE) {
            return null;
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => $actorId]);
        $credential = $actor instanceof Actor ? $this->crosspostCredential($actor, false) : null;
        if ($credential === null) {
            return null;
        }
        $meta = $credential->get('meta');
        $meta = is_string($meta) ? json_decode($meta, true) : $meta;
        $host = is_array($meta) ? trim((string)($meta['instance'] ?? '')) : '';
        if ($host === '' || !empty($meta['invalid'])) {
            return null;
        }
        $token = $this->getSecretBox()->decrypt($credential->get('secret'));
        if ($token === null || trim($token) === '') {
            return null;
        }
        return ['host' => $host, 'token' => $token, 'id' => $remoteId, 'url' => trim((string)($row['remoteurl'] ?? ''))];
    }

    /** The Mastodon client, shared with the cross-post sender. */
    public function mastodonClient(): MastodonClient
    {
        return $this->getMastodonClient();
    }

    /**
     * The link is used only when its row exists, enabled is on and the token
     * has not been invalidated. Decryption happens at send time, not here.
     */
    private function crosspostCredential(Actor $actor, bool $respectGates = true): ?Credential
    {
        try {
            $credential = $this->modx->getObject(Credential::class, [
                'actor' => (int)$actor->get('id'),
                'service' => CrosspostQueue::SERVICE_MASTODON,
            ]);
        } catch (Throwable) {
            return null;
        }
        if (!$credential instanceof Credential) {
            return null;
        }
        $meta = $credential->get('meta');
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        if (!is_array($meta)) {
            return null;
        }
        if (!$respectGates) {
            return $credential;
        }
        if (empty($meta['enabled']) || !empty($meta['invalid'])) {
            return null;
        }

        return $credential;
    }

    /**
     * The row the activity mirrors: a status id or a resource id, never both.
     *
     * @return array{kind: string, target: int}|null
     */
    private function crosspostTarget(Activity $activity): ?array
    {
        $status = (int)($activity->get('status') ?? 0);
        if ($status > 0) {
            return ['kind' => CrosspostQueue::KIND_STATUS, 'target' => $status];
        }
        $resource = (int)($activity->get('resource') ?? 0);
        if ($resource > 0) {
            return ['kind' => CrosspostQueue::KIND_RESOURCE, 'target' => $resource];
        }

        return null;
    }

    /** The queue table may be missing in the window before the upgrade runs. */
    private function crosspostQueueEnabled(): bool
    {
        try {
            return $this->getCrosspostQueue()->isInstalled();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Drain the cross-post queue. The worker calls this with no budget; a
     * publish calls it with a short one, and whatever it does not reach is
     * left to the cron worker.
     *
     * @return array{installed: bool, released: int, claimed: int, sent: int, failed: int, dead: int, skipped: int}
     */
    public function processCrossposts(int $limit = self::CROSSPOST_BATCH, ?float $budget = null): array
    {
        $summary = ['installed' => false, 'released' => 0, 'claimed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0];
        $queue = $this->getCrosspostQueue();
        if (!$queue->isInstalled()) {
            return $summary;
        }
        $summary['installed'] = true;
        $summary['released'] = $queue->releaseStale(CrosspostQueue::LEASE_TIMEOUT);
        $deadline = $budget === null ? null : microtime(true) + $budget;
        $approval = new OutboundApproval($this->modx);
        // in approval mode a row is only sent from an approved snapshot; a
        // row whose post has none stays queued, untouched, until one exists
        $eligible = $approval->enabled()
            ? fn(array $row): bool => ($row['action'] ?? '') === CrosspostQueue::ACTION_DELETE
                || $this->approvedCrosspost($approval, $row) !== null
            : null;
        $outcomes = $queue->drain($limit, $deadline, fn(array $row): array => $this->sendCrosspost($row), $eligible);
        $summary['claimed'] = count($outcomes);
        foreach ($outcomes as $outcome) {
            match ($outcome['state'] ?? '') {
                'sent' => $summary['sent']++,
                'dead' => $summary['dead']++,
                'skipped' => $summary['skipped']++,
                default => $summary['failed']++,
            };
        }

        return $summary;
    }

    /**
     * Send one claimed row. Returns the classified sender result the queue
     * settles: ok with the remote id/url, dead with a reason, retry_after for
     * a 429, or a plain failure for the backoff ladder.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sendCrosspost(array $row): array
    {
        $actor = $this->modx->getObject(Actor::class, (int)($row['actor'] ?? 0));
        if (!$actor instanceof Actor) {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_CREDENTIAL_MISSING];
        }
        $credential = $this->crosspostCredential($actor, false);
        if ($credential === null) {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_CREDENTIAL_MISSING];
        }
        $meta = $credential->get('meta');
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        if (is_array($meta) && !empty($meta['invalid'])) {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_TOKEN_INVALID];
        }
        if (is_array($meta) && empty($meta['enabled'])) {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_DISABLED];
        }
        $host = is_array($meta) ? trim((string)($meta['instance'] ?? '')) : '';
        if ($host === '') {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_INVALID_INSTANCE];
        }
        $token = $this->getSecretBox()->decrypt($credential->get('secret'));
        if ($token === null || trim($token) === '') {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_SECRET_UNREADABLE];
        }

        $action = (string)($row['action'] ?? CrosspostQueue::ACTION_CREATE);
        $remoteId = trim((string)($row['remoteid'] ?? ''));
        if ($action === CrosspostQueue::ACTION_DELETE) {
            if ($remoteId === '') {
                return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_NO_REMOTE];
            }
            $result = $this->getMastodonClient()->deleteStatus($host, $token, $remoteId);
            if (!$result['ok'] && ($result['error'] ?? null) === MastodonClient::ERROR_GONE) {
                // the status is already gone; the delete is satisfied
                return ['ok' => true, 'status' => $result['status']];
            }

            return $this->crosspostResult($result, $credential, true);
        }

        if ($action === CrosspostQueue::ACTION_UPDATE && $remoteId === '') {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_NO_REMOTE];
        }

        $approval = new OutboundApproval($this->modx);
        $payload = $approval->enabled() ? $this->approvedCrosspost($approval, $row) : $this->crosspostPayload($row);
        if ($payload === null) {
            return ['ok' => false, 'status' => null, 'dead' => true, 'error' => CrosspostQueue::REASON_MISSING];
        }
        $result = $action === CrosspostQueue::ACTION_UPDATE
            ? $this->getMastodonClient()->editStatus($host, $token, $remoteId, ['status' => $payload['status']])
            : $this->getMastodonClient()->postStatus($host, $token, $payload);

        return $this->crosspostResult($result, $credential, false);
    }

    /**
     * The Mastodon form fields of a row, composed from the live resource or
     * status. Null means the local target disappeared, which is permanent.
     *
     * @param array<string, mixed> $row
     * @return array{status: string, visibility: string}|null
     */
    private function crosspostPayload(array $row): ?array
    {
        $kind = (string)($row['kind'] ?? '');
        $target = (int)($row['target'] ?? 0);
        $limit = $this->crosspostLimit();

        if ($kind === CrosspostQueue::KIND_STATUS) {
            try {
                $status = $this->modx->getObject(Status::class, [
                    'id' => $target,
                    'actor' => (int)($row['actor'] ?? 0),
                ]);
            } catch (Throwable) {
                return null;
            }
            if (!$status instanceof Status) {
                return null;
            }
            $audience = (string)$status->get('audience');

            return [
                'status' => CrosspostContent::forStatus((string)$status->get('content'), $limit),
                'visibility' => CrosspostContent::visibility($audience),
            ];
        }

        if ($kind !== CrosspostQueue::KIND_RESOURCE) {
            return null;
        }
        try {
            $resource = $this->modx->getObject(modResource::class, $target);
        } catch (Throwable) {
            return null;
        }
        if (!$resource instanceof modResource) {
            return null;
        }
        $url = '';
        try {
            $url = (string)$this->modx->makeUrl($target, (string)$resource->get('context_key'), '', 'full');
        } catch (Throwable) {
            $url = '';
        }
        $audience = self::AUDIENCE_PUBLIC;
        $tags = [];
        try {
            $data = $this->modx->getObject(ResourceData::class, ['resource' => $target]);
            if ($data instanceof ResourceData) {
                $storedAudience = (string)$data->get('audience');
                if (in_array($storedAudience, self::AUDIENCES, true)) {
                    $audience = $storedAudience;
                }
                $tags = ActivityBuilder::parseHashtags($data->get('hashtags'));
            }
        } catch (Throwable) {
            // no tab row means the defaults: public, no tags
        }

        return [
            'status' => CrosspostContent::forResource((string)$resource->get('pagetitle'), $url, $tags, $limit),
            'visibility' => CrosspostContent::visibility($audience),
        ];
    }

    /**
     * The Mastodon form fields of a queued row taken from the newest
     * approved snapshot of its post, never from the live content. The
     * visibility follows the audience rule of the served documents.
     *
     * @param array<string, mixed> $row
     * @return array{status: string, visibility: string}|null
     */
    private function approvedCrosspost(OutboundApproval $approval, array $row): ?array
    {
        $kind = (string)($row['kind'] ?? '');
        $target = (int)($row['target'] ?? 0);
        $actor = (int)($row['actor'] ?? 0);
        $resource = $kind === CrosspostQueue::KIND_RESOURCE ? $target : 0;
        $status = $kind === CrosspostQueue::KIND_STATUS ? $target : 0;
        if ($target <= 0 || ($resource === 0 && $status === 0)) {
            return null;
        }
        $approved = $approval->newestApprovedFor($resource, $status, $actor);
        $snapshot = $approved !== null ? $approval->snapshot($approved) : null;
        $fields = $snapshot['crosspost'] ?? null;
        if (!is_array($fields) || !is_string($fields['status'] ?? null)) {
            return null;
        }
        $audience = new Audience($this->modx);
        $level = $status > 0
            ? ($audience->statusAudience($status) ?? self::AUDIENCE_FOLLOWERS)
            : ($audience->resourceAudience($resource) ?? self::AUDIENCE_FOLLOWERS);
        return [
            'status' => $fields['status'],
            'visibility' => CrosspostContent::visibility($approval->restrictAudience($level, $resource, $status, $actor)),
        ];
    }

    /** Mastodon's own per-instance limit; 500 unless the setting says otherwise. */
    private function crosspostLimit(): int
    {
        $limit = (int)$this->getOption('mastodon_character_limit', [], CrosspostContent::DEFAULT_LIMIT);

        return $limit > 0 ? $limit : CrosspostContent::DEFAULT_LIMIT;
    }

    /**
     * Map one MastodonClient result to the queue's sender contract. A 401/403
     * invalidates the stored credential so no later publish even enqueues.
     *
     * @param array{ok: bool, status: ?int, error: ?string, id?: ?string, url?: ?string, retry_after?: ?int} $result
     * @return array<string, mixed>
     */
    private function crosspostResult(array $result, Credential $credential, bool $isDelete): array
    {
        if (!empty($result['ok'])) {
            return [
                'ok' => true,
                'status' => $result['status'] ?? null,
                'remoteid' => isset($result['id']) ? (string)$result['id'] : null,
                'remoteurl' => isset($result['url']) ? (string)$result['url'] : null,
            ];
        }

        $status = isset($result['status']) && is_numeric($result['status']) ? (int)$result['status'] : null;
        $error = (string)($result['error'] ?? MastodonClient::ERROR_UNREACHABLE);
        switch ($error) {
            case MastodonClient::ERROR_UNAUTHORIZED:
                $this->invalidateCredential($credential, CrosspostQueue::REASON_TOKEN_INVALID);
                return ['ok' => false, 'status' => $status, 'dead' => true, 'error' => CrosspostQueue::REASON_TOKEN_INVALID];
            case MastodonClient::ERROR_REJECTED:
                return ['ok' => false, 'status' => $status, 'dead' => true, 'error' => CrosspostQueue::REASON_REJECTED];
            case MastodonClient::ERROR_GONE:
                return $isDelete
                    ? ['ok' => true, 'status' => $status]
                    : ['ok' => false, 'status' => $status, 'dead' => true, 'error' => CrosspostQueue::REASON_GONE];
            case MastodonClient::ERROR_INVALID_INSTANCE:
                return ['ok' => false, 'status' => $status, 'dead' => true, 'error' => CrosspostQueue::REASON_INVALID_INSTANCE];
            case MastodonClient::ERROR_RATE_LIMITED:
                return [
                    'ok' => false,
                    'status' => $status,
                    'error' => MastodonClient::ERROR_RATE_LIMITED,
                    'retry_after' => isset($result['retry_after']) ? (int)$result['retry_after'] : 60,
                ];
            default:
                return ['ok' => false, 'status' => $status, 'error' => $error];
        }
    }

    /**
     * The token is dead, not the row alone: flag the credential so the page
     * shows it and later publishes skip enqueueing. The token itself is never
     * logged; the reason is.
     */
    private function invalidateCredential(Credential $credential, string $reason): void
    {
        $meta = $credential->get('meta');
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        if (!is_array($meta)) {
            $meta = [];
        }
        $meta['invalid'] = true;
        $meta['invalid_reason'] = $reason;
        $meta['invalidon'] = time();
        $credential->set('meta', (string)json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        try {
            $credential->save();
        } catch (Throwable) {
            // the row is still marked dead; a failed save only costs the flag
        }
        $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the linked Mastodon account of actor ' . (int)$credential->get('actor') . ' rejected the token (' . $reason . '); re-link it to resume cross-posting.');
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
            if ($actor->isDeleted()) {
                $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: the actor of user {$userId} is soft-deleted, it is not resurrected.");
                return null;
            }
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
     * Suffix a username with -2, -3, ... until no actor and no retired alias
     * claims it. A renamed-away username is reserved forever, so a new actor
     * can never take it (anti-impersonation). Public so the manager's create
     * processor derives the username the same way the automatic ensure logic
     * does.
     */
    public function uniqueUsername(string $username): string
    {
        $unique = $username;
        $suffix = 1;
        while ($this->usernameTaken($unique)) {
            $suffix++;
            $unique = $username . '-' . $suffix;
        }
        if ($unique !== $username) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "ActivityPub: actor username '{$username}' is taken, using '{$unique}'.");
        }
        return $unique;
    }

    private function getDirectory(): ActorDirectory
    {
        return $this->directory ??= new ActorDirectory($this->modx);
    }

    private function getActorDocument(): ActorDocument
    {
        return $this->actorDocument ??= new ActorDocument($this->modx);
    }
}
