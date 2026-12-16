<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;

/**
 * The one place that maps local post/activity URIs back to their stored rows:
 * {owner}/posts/{id} and the URIs derived from it resolve to the ap_activity
 * row and its target (a MODX resource or an ap_status), anything else
 * (including remote URIs) resolves to null.
 */
class TargetResolver
{
    /**
     * The URI forms of a local post. The canonical one is {owner}/posts/{id};
     * the activity URI and the collection URIs point at the same row.
     */
    private const POST_URI_PATTERN = '~^%s/users/([\w\-]+)/posts/(\d+)(?:/(?:activity|replies|likes|shares))?/?$~';

    private modX $modx;
    private ?string $basePathManage;
    private ?ActivityBuilder $builder = null;
    private ?ActorDirectory $directory = null;

    /**
     * $basePathManage overrides the activitypub.base_path setting; it is only
     * set by tests. Production builds every owner URI through
     * Service::ownerUriFor().
     */
    public function __construct(modX $modx, ?string $basePathManage = null)
    {
        $this->modx = $modx;
        $this->basePathManage = $basePathManage;
    }

    /**
     * The owner URI of an actor, e.g. https://example.com/activitypub/users/alice
     * — Service::ownerUriFor(), the one owner-URI formula.
     */
    public function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    /**
     * The canonical URI of a local post: the URI of the row that published
     * it, so every alias of the post names the same object.
     */
    public function postUri(Activity $activity, Actor $actor): string
    {
        return $this->getBuilder()->canonicalUri($activity, $this->ownerUri($actor));
    }

    /**
     * The canonical URI of the local post an URI points at, or null when the
     * URI points at something else. Every alias of a post (the activity URI,
     * the collection URIs, the MODX permalink) resolves to the same URI.
     */
    public function canonicalUri(string $uri): ?string
    {
        $resolved = $this->resolve($uri);
        return $resolved === null ? null : $resolved['uri'];
    }

    /**
     * Resolve a URI to the local activity it points at, with its target.
     *
     * @return array{activity: Activity, resource: ?modResource, status: ?Status, owner: string, uri: string}|null
     */
    public function resolve(string $uri): ?array
    {
        $resolved = $this->resolvePostUri($uri) ?? $this->resolvePermalink($uri);
        if ($resolved === null) {
            return null;
        }
        [$activity, $resource, $status, $actor] = $resolved;
        return [
            'activity' => $activity,
            'resource' => $resource,
            'status' => $status,
            'owner' => $this->ownerUri($actor),
            'uri' => $this->postUri($activity, $actor),
        ];
    }

    /**
     * The row a local post URI points at.
     *
     * @return array{0: Activity, 1: ?modResource, 2: ?Status, 3: Actor}|null
     */
    private function resolvePostUri(string $uri): ?array
    {
        if (!$this->isLocalHost($uri)) {
            return null;
        }
        $path = parse_url($uri, PHP_URL_PATH) ?? '';
        $pattern = sprintf(self::POST_URI_PATTERN, preg_quote($this->basePath(), '~'));
        if (!preg_match($pattern, $path, $matches)) {
            return null;
        }
        $actor = $this->getDirectory()->forUsername($matches[1]);
        if (!$actor) {
            return null;
        }
        $activity = $this->modx->getObject(Activity::class, ['id' => (int)$matches[2], 'actor' => $actor->get('id')]);
        if (!$activity) {
            return null;
        }
        return [$activity, $this->resourceOf($activity), $this->statusOf($activity), $actor];
    }

    /**
     * The row a MODX permalink points at: a remote may have interacted with
     * the url of an object instead of its id. Only resource posts carry a
     * permalink, so a status never resolves this way.
     *
     * @return array{0: Activity, 1: ?modResource, 2: ?Status, 3: Actor}|null
     */
    private function resolvePermalink(string $uri): ?array
    {
        if (!$this->isLocalHost($uri)) {
            return null;
        }
        $resource = $this->resourceByPermalink($uri);
        if ($resource === null) {
            return null;
        }
        $activity = $this->publishedActivity((int)$resource->get('id'));
        if ($activity === null) {
            return null;
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => $activity->get('actor')]);
        if (!$actor) {
            return null;
        }
        return [$activity, $resource, null, $actor];
    }

    /**
     * The resource a MODX permalink belongs to, or null when no local
     * resource answers to that url.
     */
    private function resourceByPermalink(string $uri): ?modResource
    {
        $path = parse_url($uri, PHP_URL_PATH) ?? '';
        foreach ($this->permalinkCandidates($path) as $criteria) {
            $resource = $this->modx->getObject(modResource::class, $criteria);
            if (!$resource instanceof modResource) {
                continue;
            }
            $permalink = (string)$this->modx->makeUrl($resource->get('id'), $resource->context_key, '', 'full');
            if ($this->sameUri($permalink, $uri)) {
                return $resource;
            }
        }
        return null;
    }

    /**
     * The resources a permalink can name: the id and the alias of its last
     * path segment.
     *
     * @return array<int, array<string, int|string>>
     */
    private function permalinkCandidates(string $path): array
    {
        $segments = array_values(array_filter(explode('/', $path), fn($segment) => $segment !== ''));
        $last = end($segments);
        if (!is_string($last) || $last === '') {
            return [];
        }
        $candidates = [];
        if (preg_match('~(\d+)$~', $last, $matches)) {
            $candidates[] = ['id' => (int)$matches[1]];
        }
        if (!ctype_digit($last)) {
            $candidates[] = ['alias' => $last];
        }
        return $candidates;
    }

    /**
     * The row that published a resource, the oldest one wins.
     */
    private function publishedActivity(int $resourceId): ?Activity
    {
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'action' => ActivityBuilder::ACTION_CREATE,
            'resource' => $resourceId,
        ]);
        $c->sortby('createdon', 'ASC');
        $c->sortby('id', 'ASC');
        $c->limit(1);
        foreach ($this->modx->getIterator(Activity::class, $c) as $activity) {
            return $activity;
        }
        return null;
    }

    /**
     * The resource of an activity row, if it has one.
     */
    private function resourceOf(Activity $activity): ?modResource
    {
        if ((int)$activity->get('resource') <= 0) {
            return null;
        }
        return $this->modx->getObject(modResource::class, ['id' => (int)$activity->get('resource')]);
    }

    /**
     * The status of an activity row, if it has one.
     */
    private function statusOf(Activity $activity): ?Status
    {
        if ((int)$activity->get('status') <= 0) {
            return null;
        }
        $status = $this->modx->getObject(Status::class, ['id' => (int)$activity->get('status')]);
        return $status instanceof Status ? $status : null;
    }

    /**
     * Does the URI address the site itself?
     */
    private function isLocalHost(string $uri): bool
    {
        $host = parse_url($uri, PHP_URL_HOST);
        if (empty($host)) {
            return false;
        }
        $siteHost = parse_url(rtrim($this->modx->getOption('site_url', null, ''), '/'), PHP_URL_HOST);
        return $host === $siteHost;
    }

    /**
     * Two URIs name the same resource when they differ only in the trailing
     * slash, the query string or the fragment.
     */
    private function sameUri(string $left, string $right): bool
    {
        return $this->normalizeUri($left) === $this->normalizeUri($right);
    }

    private function normalizeUri(string $uri): string
    {
        $parts = parse_url($uri);
        if (!is_array($parts)) {
            return rtrim($uri, '/');
        }
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $host = strtolower($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = rtrim($parts['path'] ?? '', '/');
        return $scheme . '://' . $host . $port . $path;
    }

    /**
     * The path every local API URI starts with, e.g. /activitypub. A site
     * installed in a subdirectory keeps that directory in front of it.
     */
    private function basePath(): string
    {
        $siteUrl = rtrim($this->modx->getOption('site_url', null, ''), '/');
        $sitePath = parse_url($siteUrl, PHP_URL_PATH);
        $basePathManage = $this->basePathManage
            ?? Service::normalizeBasePath($this->modx->getOption('activitypub.base_path', null, null));
        return rtrim((is_string($sitePath) ? $sitePath : '') . rtrim($basePathManage, '/'), '/');
    }

    private function getBuilder(): ActivityBuilder
    {
        return $this->builder ??= new ActivityBuilder($this->modx);
    }

    private function getDirectory(): ActorDirectory
    {
        return $this->directory ??= new ActorDirectory($this->modx);
    }
}
