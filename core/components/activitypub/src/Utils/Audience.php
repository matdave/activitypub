<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;

/**
 * The effective audience of a local post, shared by the request policy
 * (AccessControl), the outbox listing, the inbound inbox listing and the
 * NodeInfo counts. A save appends an Update row, so the newest
 * Create/Update/Delete row of a (resource, actor) pair decides; the stored
 * ap_resource audience is only the fallback when no history exists.
 */
final class Audience
{
    /** The audiences an anonymous fetcher may see. */
    public const VISIBLE = [Service::AUDIENCE_PUBLIC, Service::AUDIENCE_UNLISTED];

    private modX $modx;

    /** @var array<string,string> effectiveAudience() memoized by resource:actor */
    private array $audiences = [];

    /** @var array<int,string|null> resourceAudience() memoized by resource */
    private array $resourceAudiences = [];

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * The effective audience of the post an activity row belongs to:
     * public, unlisted or followers, from the newest Create/Update/Delete
     * row of the (resource, actor) pair. A Delete is not restricted (a
     * tombstone carries no content) and a missing history falls back to the
     * resource's stored audience, then to public.
     */
    public function effectiveAudience(Activity $row): string
    {
        $resource = (int)$row->get('resource');
        $actor = (int)$row->get('actor');
        if ($resource <= 0 || $actor <= 0) {
            return $this->storedResourceAudience($resource);
        }

        $key = $resource . ':' . $actor;
        if (!array_key_exists($key, $this->audiences)) {
            $newest = $this->newestRow($resource, $actor);
            if ($newest === null) {
                $this->audiences[$key] = $this->storedResourceAudience($resource);
            } elseif ((string)$newest->get('action') === ActivityBuilder::ACTION_DELETE) {
                $this->audiences[$key] = Service::AUDIENCE_PUBLIC;
            } else {
                $this->audiences[$key] = $this->audienceOfRow($newest);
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
                $this->resourceAudiences[$resource] = $this->audienceOfRow($newest);
            }
        }
        return $this->resourceAudiences[$resource];
    }

    /** Can an anonymous fetcher see the post stored as $resource? */
    public function isPublicResource(int $resource): bool
    {
        $audience = $this->resourceAudience($resource);
        return $audience !== null && in_array($audience, self::VISIBLE, true);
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
     * The Create activities of the currently visible posts, newest first:
     * one per (resource, actor) whose newest row is not a tombstone. Rows
     * append chronologically, so the id decides what is newest — an edit
     * keeps the post listed by its Create row, a Delete retracts it
     * entirely, and a later Create republishes it once. Update and Delete
     * rows never appear as items, so paging stays consistent with the
     * visible count.
     *
     * @param iterable<Activity> $rows every candidate row, in any order
     * @param string|string[]|null $audiences optional effective-audience filter
     * @return array<int, array{row: Activity, audience: string}> the
     *         representative Create rows with the effective audience of the
     *         newest row of their resource, createdon DESC
     */
    public function visiblePosts(iterable $rows, string|array|null $audiences = null): array
    {
        $newest = [];   // resource:actor => newest row seen, by id
        $creates = [];  // resource:actor => [id, row] of the newest Create row seen
        foreach ($rows as $row) {
            $key = (int)$row->get('resource') . ':' . (int)$row->get('actor');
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

        $posts = [];
        foreach ($newest as $key => $newestRow) {
            if ((string)$newestRow->get('action') === ActivityBuilder::ACTION_DELETE || !isset($creates[$key])) {
                continue;
            }
            $posts[] = [
                'row' => $creates[$key]['row'],
                'audience' => $this->audienceOfRow($newestRow),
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

    /** The newest Create/Update/Delete row of a (resource, actor) pair, or of the resource. */
    private function newestRow(int $resource, ?int $actor = null): ?Activity
    {
        $c = $this->modx->newQuery(Activity::class);
        $where = [
            'resource' => $resource,
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE,
            ],
        ];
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
