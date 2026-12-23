<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use Throwable;

/**
 * Outbound approval (activitypub.require_approval).
 *
 * With the setting on, every Create and Update of a local post (a resource
 * or a status) is written pending, with a snapshot of the post frozen at
 * that moment. Nothing about the post leaves the site until a moderator
 * approves that exact snapshot: deliveries, cross-posts and every served
 * document (outbox, post, activity, collections) read the newest approved
 * snapshot, never the live resource or status. A later edit therefore
 * cannot reach the fediverse until it is reviewed too.
 *
 * Retractions are never held: a Delete, an unpublished resource or a
 * deleted status takes effect at once, and an audience narrowed after
 * approval narrows at once, while a widened audience waits for review.
 *
 * Rows written before the setting was on carry no snapshot; in approval
 * mode they are treated as unreviewed until a moderator approves them.
 * Likes, boosts, follows and actor updates are not posts and are not held.
 *
 * The check fails closed: when the approved/snapshot columns are missing
 * (the schema upgrade has not run), no post is publishable.
 */
final class OutboundApproval
{
    public const SETTING = 'activitypub.require_approval';

    /** The audience levels from the most to the least restrictive */
    private const AUDIENCE_RANK = [
        Service::AUDIENCE_FOLLOWERS => 0,
        Service::AUDIENCE_UNLISTED => 1,
        Service::AUDIENCE_PUBLIC => 2,
    ];

    private ?bool $ready = null;

    /** @var array<string, Activity|null> newestApproved() memoized by target */
    private array $approved = [];

    public function __construct(private modX $modx)
    {
    }

    public function enabled(): bool
    {
        return filter_var($this->modx->getOption(self::SETTING, null, false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Do the ap_activity approved and snapshot columns exist? */
    public function isReady(): bool
    {
        if ($this->ready !== null) {
            return $this->ready;
        }
        $this->ready = false;
        try {
            if (!$this->modx->pdo) {
                $this->modx->connect();
            }
            $table = $this->modx->getTableName(Activity::class);
            if ($this->modx->pdo && $table
                && $this->modx->pdo->query("SELECT `approved` FROM {$table} LIMIT 0")
                && $this->modx->pdo->query("SELECT `snapshot` FROM {$table} LIMIT 0")) {
                return $this->ready = true;
            }
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: outbound approval schema unavailable: ' . $e->getMessage());
            return false;
        }
        $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: outbound approval schema unavailable; run the package upgrade to add ap_activity.approved and ap_activity.snapshot.');
        return false;
    }

    /** Is the row a Create or Update of a local post, the rows approval holds? */
    public static function gated(Activity $row): bool
    {
        return in_array((string)$row->get('action'), [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE], true)
            && ((int)$row->get('resource') > 0 || (int)$row->get('status') > 0);
    }

    /** Is the row a post row whose content approval governs (any action)? */
    public static function hasTarget(Activity $row): bool
    {
        return (int)$row->get('resource') > 0 || (int)$row->get('status') > 0;
    }

    /** Has the row been approved? A NULL column reads as the column default, approved. */
    public static function isApproved(Activity $row): bool
    {
        $approved = $row->get('approved');
        return $approved === null || (int)$approved === 1;
    }

    /**
     * May this row federate and be served? Always yes with approval off and
     * for a row approval does not hold; otherwise only an approved row with
     * a readable snapshot.
     */
    public function publishable(Activity $row): bool
    {
        if (!$this->enabled() || !self::gated($row)) {
            return true;
        }
        return $this->isReady() && self::isApproved($row) && $this->snapshot($row) !== null;
    }

    /**
     * May a fetch of this row (post, activity or collection URI) be
     * answered? With approval on: not for a pending row, and not for a post
     * that has no approved snapshot yet. A Delete row is always servable.
     */
    public function servable(Activity $row): bool
    {
        if (!$this->enabled() || !self::hasTarget($row)) {
            return true;
        }
        if (self::gated($row) && !self::isApproved($row)) {
            return false;
        }
        return (string)$row->get('action') === ActivityBuilder::ACTION_DELETE || $this->newestApproved($row) !== null;
    }

    /**
     * The decoded snapshot of a row, null when it has none or it is unusable.
     *
     * @return array{activity: array, audience: string, crosspost: array|null}|null
     */
    public function snapshot(Activity $row): ?array
    {
        return self::decode($row->get('snapshot'));
    }

    /** @return array{activity: array, audience: string, crosspost: array|null}|null */
    public static function decode(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot) || !is_array($snapshot['activity'] ?? null)
            || !is_array($snapshot['activity']['object'] ?? null)
            || !isset(self::AUDIENCE_RANK[$snapshot['audience'] ?? ''])) {
            return null;
        }
        $snapshot['crosspost'] = is_array($snapshot['crosspost'] ?? null) ? $snapshot['crosspost'] : null;
        return $snapshot;
    }

    /** The JSON stored for a snapshot: one encoding, so its hash is stable. */
    public static function encode(array $snapshot): string
    {
        return (string)json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The fingerprint a moderator approves: what they previewed must be
     * exactly what is stored when the approval lands.
     */
    public static function hash(string $encoded): string
    {
        return md5($encoded);
    }

    /**
     * The newest approved Create/Update row with a snapshot for the post of
     * $row (same target and actor), null when the post has none.
     */
    public function newestApproved(Activity $row): ?Activity
    {
        return $this->newestApprovedFor((int)$row->get('resource'), (int)$row->get('status'), (int)$row->get('actor'));
    }

    public function newestApprovedFor(int $resource, int $status, int $actor): ?Activity
    {
        $key = ($status > 0 ? 's' . $status : 'r' . $resource) . ':' . $actor;
        if (array_key_exists($key, $this->approved)) {
            return $this->approved[$key];
        }
        $newest = null;
        if (($status > 0 || $resource > 0) && $this->isReady()) {
            try {
                foreach ($this->modx->getIterator(Activity::class, $this->targetCriteria($resource, $status, $actor)) as $candidate) {
                    if ($candidate instanceof Activity && self::gated($candidate) && self::isApproved($candidate)
                        && $this->snapshot($candidate) !== null
                        && ($newest === null || (int)$candidate->get('id') > (int)$newest->get('id'))) {
                        $newest = $candidate;
                    }
                }
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to read the approved snapshots: ' . $e->getMessage());
                $newest = null;
            }
        }
        return $this->approved[$key] = $newest;
    }

    /**
     * The pending (unapproved) Create/Update row of a post, the newest when
     * several exist, or null.
     */
    public function pendingRow(int $resource, int $status, int $actor): ?Activity
    {
        if (!$this->isReady()) {
            return null;
        }
        $pending = null;
        foreach ($this->modx->getIterator(Activity::class, $this->targetCriteria($resource, $status, $actor)) as $candidate) {
            if ($candidate instanceof Activity && self::gated($candidate) && !self::isApproved($candidate)
                && ($pending === null || (int)$candidate->get('id') > (int)$pending->get('id'))) {
                $pending = $candidate;
            }
        }
        return $pending;
    }

    /**
     * Every pending Create/Update row of a post.
     *
     * @return Activity[]
     */
    public function pendingRows(int $resource, int $status, int $actor): array
    {
        if (!$this->isReady()) {
            return [];
        }
        $rows = [];
        foreach ($this->modx->getIterator(Activity::class, $this->targetCriteria($resource, $status, $actor)) as $candidate) {
            if ($candidate instanceof Activity && self::gated($candidate) && !self::isApproved($candidate)) {
                $rows[] = $candidate;
            }
        }
        return $rows;
    }

    /**
     * The audience a served or delivered document may carry: never wider
     * than the newest approved snapshot. With approval off (or for a post
     * approval does not govern) the live audience passes unchanged; a post
     * with no approved snapshot is followers-only at most.
     */
    public function restrictAudience(string $live, int $resource, int $status, int $actor): string
    {
        if (!$this->enabled() || ($resource <= 0 && $status <= 0)) {
            return $live;
        }
        $approvedRow = $this->newestApprovedFor($resource, $status, $actor);
        $snapshot = $approvedRow !== null ? $this->snapshot($approvedRow) : null;
        $approved = $snapshot['audience'] ?? Service::AUDIENCE_FOLLOWERS;
        $liveRank = self::AUDIENCE_RANK[$live] ?? self::AUDIENCE_RANK[Service::AUDIENCE_PUBLIC];
        return $liveRank <= self::AUDIENCE_RANK[$approved] ? $live : $approved;
    }

    /** Drop the memoized lookups, after a review changed the rows. */
    public function forget(): void
    {
        $this->approved = [];
    }

    /** @return array<string, int> */
    private function targetCriteria(int $resource, int $status, int $actor): array
    {
        $criteria = $status > 0 ? ['status' => $status] : ['resource' => $resource];
        if ($actor > 0) {
            $criteria['actor'] = $actor;
        }
        return $criteria;
    }
}
