<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;

/**
 * The effective audience of a local post, shared by the request policy
 * (AccessControl), the outbox listing, the inbound inbox listing and the
 * NodeInfo counts.
 *
 * A post has exactly one target kind (Service::singleTarget()): a MODX
 * resource or a standalone ap_status. A resource save appends an Update row,
 * so the newest Create/Update/Delete row of a (resource, actor) pair decides;
 * a status carries its current audience on the ap_status row, which stays
 * authoritative even when an audience-only edit writes an Update row (see
 * Service::updateStatus()). A Delete is not restricted either way.
 */
final class Audience
{
    /** The audiences an anonymous fetcher may see. */
    public const VISIBLE = [Service::AUDIENCE_PUBLIC, Service::AUDIENCE_UNLISTED];

    private modX $modx;

    /** @var array<string,string> effectiveAudience() memoized by target:actor */
    private array $audiences = [];

    /** @var array<int,string|null> resourceAudience() memoized by resource */
    private array $resourceAudiences = [];

    /** @var array<int,string|null> statusAudience() memoized by status */
    private array $statusAudiences = [];

    private ?OutboundApproval $approval = null;

    /**
     * $live skips the outbound approval rule: the audience the author chose,
     * read only to freeze a snapshot for review. Everything served or
     * delivered uses the default, which never exceeds the approved audience.
     */
    public function __construct(modX $modx, private bool $live = false)
    {
        $this->modx = $modx;
    }

    /**
     * In approval mode a post is never wider than its newest approved
     * snapshot: a narrowed audience applies at once, a widened one waits
     * for review.
     */
    private function approved(string $audience, int $resource, int $status, int $actor): string
    {
        if ($this->live) {
            return $audience;
        }
        $this->approval ??= new OutboundApproval($this->modx);
        return $this->approval->restrictAudience($audience, $resource, $status, $actor);
    }

    /**
     * The effective audience of the post an activity row belongs to:
     * public, unlisted or followers. A resource reads the newest
     * Create/Update/Delete row of the (resource, actor) pair, a status reads
     * ap_status.audience and falls back to public when the row is missing. A
     * Delete is not restricted (a tombstone carries no content).
     */
    public function effectiveAudience(Activity $row): string
    {
        $status = (int)$row->get('status');
        $actor = (int)$row->get('actor');
        if ($status > 0) {
            $key = 's:' . $status . ':' . $actor;
            if (!array_key_exists($key, $this->audiences)) {
                $newest = $actor > 0 ? $this->newestRow(0, $actor, $status) : null;
                $this->audiences[$key] = $newest !== null
                    && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE
                    ? Service::AUDIENCE_PUBLIC
                    : $this->approved($this->storedStatusAudience($status), 0, $status, $actor);
            }
            return $this->audiences[$key];
        }

        $resource = (int)$row->get('resource');
        if ($resource <= 0 || $actor <= 0) {
            return $this->storedResourceAudience($resource);
        }

        $key = 'r:' . $resource . ':' . $actor;
        if (!array_key_exists($key, $this->audiences)) {
            $newest = $this->newestRow($resource, $actor);
            if ($newest === null) {
                $this->audiences[$key] = $this->storedResourceAudience($resource);
            } elseif ((string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
                $this->audiences[$key] = Service::AUDIENCE_PUBLIC;
            } else {
                $this->audiences[$key] = $this->approved($this->audienceOfRow($newest), $resource, 0, $actor);
            }
        }
        return $this->audiences[$key];
    }

    /**
     * The audience of the local post stored as $resource, or null when no
     * post history exists or the newest row is a Delete (the post is gone).
     * Used where only the resource id is known, not a representative row.
     */
    public function resourceAudience(int $resource): ?string
    {
        if ($resource <= 0) {
            return null;
        }
        if (!array_key_exists($resource, $this->resourceAudiences)) {
            $newest = $this->newestRow($resource);
            if ($newest === null || (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
                $this->resourceAudiences[$resource] = null;
            } else {
                $this->resourceAudiences[$resource] = $this->approved($this->audienceOfRow($newest), $resource, 0, (int)$newest->get('actor'));
            }
        }
        return $this->resourceAudiences[$resource];
    }

    /**
     * The audience of the local post stored as $status, or null when the
     * status is missing or retracted. The ap_status row is authoritative.
     */
    public function statusAudience(int $status): ?string
    {
        if ($status <= 0) {
            return null;
        }
        if (!array_key_exists($status, $this->statusAudiences)) {
            $this->statusAudiences[$status] = $this->loadStatusAudience($status);
        }
        $audience = $this->statusAudiences[$status];
        return $audience === null ? null : $this->approved($audience, 0, $status, 0);
    }

    /** Can an anonymous fetcher see the post stored as $resource? */
    public function isPublicResource(int $resource): bool
    {
        $audience = $this->resourceAudience($resource);
        return $audience !== null && in_array($audience, self::VISIBLE, true);
    }

    /** Can an anonymous fetcher see the post stored as $status? */
    public function isPublicStatus(int $status): bool
    {
        $audience = $this->statusAudience($status);
        return $audience !== null && in_array($audience, self::VISIBLE, true);
    }

    /**
     * Is the status retracted (its newest Create/Update/Delete row is a
     * Delete)? A status with no rows is not deleted.
     */
    public function statusDeleted(int $statusId, ?int $actor = null): bool
    {
        if ($statusId <= 0) {
            return false;
        }
        $newest = $this->newestRow(0, $actor, $statusId);
        return $newest !== null && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE;
    }

    /**
     * Can an anonymous fetcher see the post of an inbound row: a status
     * target when set, a resource target otherwise?
     */
    public function isPublicTarget(int $resource, int $status): bool
    {
        return $status > 0 ? $this->isPublicStatus($status) : $this->isPublicResource($resource);
    }

    /** Is the row's effective audience one an anonymous fetcher may see? */
    public function isPubliclyVisible(Activity $row): bool
    {
        return in_array($this->effectiveAudience($row), self::VISIBLE, true);
    }

    /**
     * The audience carried by one row's addressing, without a history
     * lookup. The public flag is the reliable marker: a followers-only row
     * carries public=0 even on a placeholder base, where to is empty.
     */
    public function audienceOfRow(Activity $row): string
    {
        if ((int)$row->get('public') === 0) {
            return Service::AUDIENCE_FOLLOWERS;
        }
        $to = $this->decodeAudience($row->get('to'));
        if (in_array(ActivityBuilder::PUBLIC_AUDIENCE, $to, true)) {
            return Service::AUDIENCE_PUBLIC;
        }
        $cc = $this->decodeAudience($row->get('cc'));
        if (in_array(ActivityBuilder::PUBLIC_AUDIENCE, $cc, true)) {
            return Service::AUDIENCE_UNLISTED;
        }
        // no marker either way: fail open, genuinely public data stays public
        return Service::AUDIENCE_PUBLIC;
    }

    /**
     * The to/cc addressing of a row's current audience: the effective
     * audience of the live status or newest resource row, mapped through the
     * same rule createActivityRow() writes. A served document reads this,
     * never the row's stored columns, so an older row of a post that changed
     * audience can never advertise the stale addressing.
     *
     * @return array{to: list<string>, cc: list<string>, public: int}
     */
    public function addressingFor(Activity $row, string $owner): array
    {
        $placeholder = Service::isPlaceholderUrl((string)$this->modx->getOption('site_url', null, ''));
        return self::addressingForLevel($this->effectiveAudience($row), $owner, $placeholder);
    }

    /**
     * The one audience-level to addressing mapping, shared by the writers
     * (Service::audienceFor()) and the readers (addressingFor()). On a
     * placeholder base the followers collection is omitted on every branch.
     *
     * @return array{to: list<string>, cc: list<string>, public: int}
     */
    public static function addressingForLevel(string $audience, string $owner, bool $placeholder): array
    {
        if (!in_array($audience, Service::AUDIENCES, true)) {
            $audience = Service::AUDIENCE_PUBLIC;
        }
        $followers = $placeholder ? [] : [$owner . '/followers'];
        return match ($audience) {
            Service::AUDIENCE_UNLISTED => [
                'to' => $followers,
                'cc' => [ActivityBuilder::PUBLIC_AUDIENCE],
                'public' => 1,
            ],
            Service::AUDIENCE_FOLLOWERS => [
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
     * The Create activities of the currently visible posts, newest first:
     * one per target (status id when set, resource id otherwise) and actor
     * whose newest row is not a tombstone. Rows append chronologically, so
     * the id decides what is newest — an edit keeps the post listed by its
     * Create row, a Delete retracts it entirely, and a later Create
     * republishes it once. Update and Delete rows never appear as items, so
     * paging stays consistent with the visible count.
     *
     * The audience of a status is read from ap_status (an audience-only edit
     * writes no Update row), the audience of a resource from the newest row's
     * addressing; the status rows of a page are primed in one query.
     *
     * @param iterable<Activity> $rows every candidate row, in any order
     * @param string|string[]|null $audiences optional effective-audience filter
     * @return array<int, array{row: Activity, audience: string}> the
     *         representative Create rows with the effective audience of the
     *         post, createdon DESC
     */
    public function visiblePosts(iterable $rows, string|array|null $audiences = null): array
    {
        $newest = [];   // target:actor => newest row seen, by id
        $creates = [];  // target:actor => [id, row] of the newest Create row seen
        foreach ($rows as $row) {
            $key = $this->targetKey($row) . ':' . (int)$row->get('actor');
            $id = (int)$row->get('id');
            if (!isset($newest[$key]) || $id > (int)$newest[$key]->get('id')) {
                $newest[$key] = $row;
            }
            if ((string)$row->get('action') === ActivityBuilder::ACTION_CREATE
                && (!isset($creates[$key]) || $id > $creates[$key]['id'])
            ) {
                $creates[$key] = ['id' => $id, 'row' => $row];
            }
        }

        $statusIds = [];
        foreach ($newest as $newestRow) {
            $status = (int)$newestRow->get('status');
            if ($status > 0) {
                $statusIds[$status] = $status;
            }
        }
        $this->primeStatusAudiences(array_values($statusIds));

        $posts = [];
        foreach ($newest as $key => $newestRow) {
            if ((string)$newestRow->get('action') === ActivityBuilder::ACTION_DELETE || !isset($creates[$key])) {
                continue;
            }
            $status = (int)$newestRow->get('status');
            $posts[] = [
                'row' => $creates[$key]['row'],
                'audience' => $this->approved(
                    $status > 0
                        ? ($this->statusAudiences[$status] ?? Service::AUDIENCE_PUBLIC)
                        : $this->audienceOfRow($newestRow),
                    (int)$newestRow->get('resource'),
                    $status,
                    (int)$newestRow->get('actor'),
                ),
            ];
        }

        if ($audiences !== null) {
            $allowed = is_array($audiences) ? $audiences : [$audiences];
            $posts = array_values(array_filter(
                $posts,
                fn(array $post) => in_array($post['audience'], $allowed, true),
            ));
        }

        usort($posts, fn(array $a, array $b) =>
            ((int)$b['row']->get('createdon') <=> (int)$a['row']->get('createdon'))
            ?: ((int)$b['row']->get('id') <=> (int)$a['row']->get('id')));
        return $posts;
    }

    /**
     * Load the audiences of the given statuses in one query, the same
     * per-page batching shape as the canonical id map.
     *
     * @param int[] $statusIds
     */
    public function primeStatusAudiences(array $statusIds): void
    {
        $missing = [];
        foreach ($statusIds as $statusId) {
            $statusId = (int)$statusId;
            if ($statusId > 0 && !array_key_exists($statusId, $this->statusAudiences)) {
                $missing[$statusId] = $statusId;
            }
        }
        if ($missing === []) {
            return;
        }
        try {
            $c = $this->modx->newQuery(Status::class);
            $c->where(['id:IN' => array_values($missing)]);
            $rows = [];
            foreach ($this->modx->getIterator(Status::class, $c) as $row) {
                $rows[(int)$row->get('id')] = $row;
            }
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($missing as $statusId) {
            // a missing status (or a failed read) fails open as public
            $this->statusAudiences[$statusId] = isset($rows[$statusId])
                ? $this->audienceFromStatusRow($rows[$statusId])
                : Service::AUDIENCE_PUBLIC;
        }
    }

    /**
     * The newest Create/Update/Delete row of a target, or of the resource
     * when no status id is given.
     */
    private function newestRow(int $resource, ?int $actor = null, int $status = 0): ?Activity
    {
        $c = $this->modx->newQuery(Activity::class);
        $where = [
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE,
            ],
        ];
        if ($status > 0) {
            $where['status'] = $status;
        } else {
            $where['resource'] = $resource;
        }
        if ($actor !== null) {
            $where['actor'] = $actor;
        }
        $c->where($where);
        $c->sortby('id', 'DESC');
        $c->limit(1);
        return $this->modx->getObject(Activity::class, $c);
    }

    private function storedResourceAudience(int $resource): string
    {
        if ($resource <= 0) {
            return Service::AUDIENCE_PUBLIC;
        }
        $stored = $this->modx->getObject(ResourceData::class, ['resource' => $resource]);
        $audience = $stored?->get('audience');
        return in_array($audience, Service::AUDIENCES, true) ? $audience : Service::AUDIENCE_PUBLIC;
    }

    /** The stored audience of a status, public when the row is missing. */
    private function storedStatusAudience(int $status): string
    {
        if (!array_key_exists($status, $this->statusAudiences)) {
            $this->statusAudiences[$status] = $this->loadStatusAudience($status);
        }
        return $this->statusAudiences[$status] ?? Service::AUDIENCE_PUBLIC;
    }

    /** Read one status row; null when it is missing or retracted. */
    private function loadStatusAudience(int $status): ?string
    {
        $newest = $this->newestRow(0, null, $status);
        if ($newest !== null && (string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
            return null;
        }
        try {
            $row = $this->modx->getObject(Status::class, ['id' => $status]);
        } catch (\Throwable) {
            return null;
        }
        return $row instanceof Status ? $this->audienceFromStatusRow($row) : null;
    }

    private function audienceFromStatusRow(Status $row): string
    {
        $audience = $row->get('audience');
        return in_array($audience, Service::AUDIENCES, true) ? $audience : Service::AUDIENCE_PUBLIC;
    }

    private function targetKey(Activity $row): string
    {
        $status = (int)$row->get('status');
        return $status > 0 ? 's' . $status : 'r' . (int)$row->get('resource');
    }

    private function decodeAudience(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter($decoded, 'is_string'));
    }
}
