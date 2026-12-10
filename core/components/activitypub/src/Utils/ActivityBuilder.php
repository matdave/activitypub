<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\ResourceData;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;
use Throwable;

/**
 * Single source of truth for outgoing activity JSON-LD, shared by the
 * ActivityStream controllers and (from Phase 3b) the delivery pipeline.
 */
class ActivityBuilder
{
    /** Same @context ActivityStream/Actor.php serves for the actor document */
    public const CONTEXT = [
        'https://www.w3.org/ns/activitystreams',
        [
            'manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers',
        ],
    ];

    public const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';

    public const ACTION_CREATE = 'Create';
    public const ACTION_UPDATE = 'Update';
    public const ACTION_DELETE = 'Delete';

    /** Object type stored on Create/Update rows for MODX resources */
    public const OBJECT_TYPE = 'Note';
    /** Object type stored on Delete rows; the AP tombstone type */
    public const TOMBSTONE_TYPE = 'Tombstone';

    /** The most entries the ap_resource hashtags field may carry */
    public const HASHTAG_MAX_TAGS = 25;
    /** The most characters of one hashtag from the ap_resource hashtags field */
    public const HASHTAG_MAX_LENGTH = 100;
    /**
     * The punctuation parseHashtags() forgives around an entry before the
     * shape rule judges it — a stray sentence dot must not cost the tag
     */
    public const HASHTAG_TRIM = '.,;:!?"';
    /**
     * The one hashtag shape on every layer, mirroring the mentions hashtag
     * class (`[\p{L}\p{N}_]`, Mentions::PATTERN): unicode letters, numbers
     * and underscore, joined by single hyphens that stay inside — never
     * leading, trailing or doubled. One character is enough: the mentions
     * pattern needs two to avoid false positives in prose, while a stored
     * tag is explicit manager input.
     */
    private const HASHTAG_SHAPE = '~^[\p{L}\p{N}_]+(?:-[\p{L}\p{N}_]+)*$~u';

    /** The collections a published post exposes */
    public const COLLECTIONS = ['replies', 'likes', 'shares'];

    private modX $modx;
    private InboundCounts $counts;
    private ?Mentions $mentions;
    /** @var array<string, array{replies:int,likes:int,shares:int}> */
    private array $countCache = [];
    /** @var array<string, array{id:int, createdon:int}> the row that published a resource, keyed by actor and resource */
    private array $canonicalIds = [];
    /** @var array<int, string[]> the clean hashtags of the ap_resource rows, keyed by resource */
    private array $tagCache = [];
    /** resources whose ap_resource row was already read (a miss is remembered too) */
    private array $tagsLoaded = [];

    public function __construct(modX $modx, ?InboundCounts $counts = null, ?Mentions $mentions = null)
    {
        $this->modx = $modx;
        $this->counts = $counts ?? new InboundCounts($modx);
        $this->mentions = $mentions;
    }

    /**
     * The canonical URI of a local post.
     */
    public static function postUri(string $owner, int|string $activityId): string
    {
        return $owner . '/posts/' . $activityId;
    }

    /**
     * The canonical URI of the post a row belongs to: the URI of the Create
     * row that published it. Every later save appends an Update row, and the
     * object keeps the id of the publication, so a remote server updates the
     * object it already knows instead of collecting a new one.
     */
    public function canonicalUri(Activity $activity, string $owner): string
    {
        return self::postUri($owner, $this->canonicalId($activity));
    }

    /**
     * The id of the row that published the resource of a row: the earliest
     * Create row of the same actor. A resource without a Create row (rows
     * written before the ids were stable) falls back to its earliest row.
     */
    public function canonicalId(Activity $activity): int
    {
        $resource = (int)$activity->get('resource');
        $actor = (int)$activity->get('actor');
        if ($resource <= 0) {
            return (int)$activity->get('id');
        }
        $key = $actor . '|' . $resource;
        if (!isset($this->canonicalIds[$key])) {
            $this->loadCanonicalIds([$actor], [$resource]);
        }
        return $this->canonicalIds[$key]['id'] ?? (int)$activity->get('id');
    }

    /**
     * Load the row that published every given resource, with one query for a
     * whole page of posts.
     *
     * @param Activity[] $activities
     */
    public function primeCanonicalIds(array $activities): void
    {
        $actors = [];
        $resources = [];
        foreach ($activities as $activity) {
            $resource = (int)$activity->get('resource');
            if ($resource <= 0) {
                continue;
            }
            $actor = (int)$activity->get('actor');
            $actors[$actor] = $actor;
            $resources[$resource] = $resource;
        }
        if ($resources === []) {
            return;
        }
        $this->loadCanonicalIds(array_values($actors), array_values($resources));
    }

    /**
     * The Create rows of the given resources in one query, plus the earliest
     * row of the resources that have none.
     *
     * @param int[] $actors
     * @param int[] $resources
     */
    private function loadCanonicalIds(array $actors, array $resources): void
    {
        $pairs = [];
        foreach ($actors as $actor) {
            foreach ($resources as $resource) {
                if ($resource <= 0) {
                    continue;
                }
                $key = $actor . '|' . $resource;
                if (isset($this->canonicalIds[$key])) {
                    continue;
                }
                $pairs[$key] = [$actor, $resource];
            }
        }
        if ($pairs === []) {
            return;
        }
        $queryActors = [];
        $queryResources = [];
        foreach ($pairs as [$actor, $resource]) {
            $queryActors[$actor] = $actor;
            $queryResources[$resource] = $resource;
        }
        $queryActors = array_values($queryActors);
        $queryResources = array_values($queryResources);

        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'action' => self::ACTION_CREATE,
            'actor:IN' => $queryActors,
            'resource:IN' => $queryResources,
        ]);
        $c->sortby('createdon', 'ASC');
        $c->sortby('id', 'ASC');
        foreach ($this->modx->getIterator(Activity::class, $c) as $row) {
            $this->rememberCanonical((int)$row->get('actor'), (int)$row->get('resource'), $row);
        }

        // a resource without a Create row falls back to its earliest row
        $missingActors = [];
        $missingResources = [];
        $fallbackKeys = [];
        foreach ($pairs as $key => [$actor, $resource]) {
            if (isset($this->canonicalIds[$key])) {
                continue;
            }
            $fallbackKeys[$key] = true;
            $missingActors[$actor] = $actor;
            $missingResources[$resource] = $resource;
        }
        if ($missingResources === []) {
            return;
        }
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'actor:IN' => array_values($missingActors),
            'resource:IN' => array_values($missingResources),
        ]);
        $c->sortby('createdon', 'ASC');
        $c->sortby('id', 'ASC');
        foreach ($this->modx->getIterator(Activity::class, $c) as $row) {
            $actor = (int)$row->get('actor');
            $resource = (int)$row->get('resource');
            if (!isset($fallbackKeys[$actor . '|' . $resource])) {
                // another actor's Create row already names the canonical id
                continue;
            }
            $this->rememberCanonical($actor, $resource, $row);
        }
    }

    /**
     * Remember the row that published a resource, the oldest one wins.
     */
    private function rememberCanonical(int $actor, int $resource, Activity $row): void
    {
        $key = $actor . '|' . $resource;
        $id = (int)$row->get('id');
        $createdon = (int)$row->get('createdon');
        $known = $this->canonicalIds[$key] ?? null;
        if ($known !== null && ($createdon > $known['createdon'] || ($createdon === $known['createdon'] && $id >= $known['id']))) {
            return;
        }
        $this->canonicalIds[$key] = ['id' => $id, 'createdon' => $createdon];
    }

    /**
     * The URI of the activity that published a local post.
     */
    public static function activityUri(string $owner, int|string $activityId): string
    {
        return self::postUri($owner, $activityId) . '/activity';
    }

    /**
     * Build the complete activity JSON-LD for an ap_activity row.
     * $owner is the actor URI, e.g. https://example.com/activitypub/users/alice
     */
    public function buildActivity(Activity $activity, string $owner): array
    {
        $activityJson = [
            '@context' => self::CONTEXT,
            'id' => self::activityUri($owner, $activity->get('id')),
            'type' => $activity->get('action'),
            'actor' => $owner,
            'published' => $activity->formatTime($activity->get('createdon')),
            'to' => $this->decodeAudience($activity->get('to'), [self::PUBLIC_AUDIENCE]),
            'cc' => $this->decodeAudience($activity->get('cc'), [$owner . '/followers']),
        ];

        if ($activity->get('resource')) {
            $object = $this->buildObject($activity, $owner);
            $activityJson['object'] = $object;
            // mentioned actors join the stored cc without displacing it
            $mentionTargets = [];
            foreach (($object['tag'] ?? []) as $tag) {
                if (is_array($tag) && ($tag['type'] ?? null) === 'Mention' && is_string($tag['href'] ?? null) && $tag['href'] !== '') {
                    $mentionTargets[] = $tag['href'];
                }
            }
            if ($mentionTargets !== []) {
                $activityJson['cc'] = array_values(array_unique(array_merge($activityJson['cc'], $mentionTargets)));
            }
        }

        return $activityJson;
    }

    /**
     * Build the object of an activity: the rendered resource, or the minimal
     * tombstone form when it is gone, unpublished or deleted.
     */
    public function buildObject(Activity $activity, string $owner): array
    {
        /**
         * @var $resource modResource
         */
        $resource = $activity->getOne('Resource');
        if (empty($resource) || !$resource->get('published') || $resource->get('deleted')) {
            return [
                'id' => $this->canonicalUri($activity, $owner),
                'type' => $activity->get('type'),
                'published' => $activity->formatTime($activity->get('createdon')),
            ];
        }

        $noteDate = ($activity->get('action') == 'Create') ?
            $resource->get('publishedon') :
            $resource->get('editedon');

        $lang = $this->modx->getOption('cultureKey', [], '');
        // parse once; content and contentMap carry the same rendered output
        $content = $activity->parseContent();
        // mentions and hashtags become links, tags and cc addressing
        $mentions = $this->getMentions()->process($content, $this->siteUrl());
        $content = $mentions['content'];
        $object = [
            'id' => $this->canonicalUri($activity, $owner),
            'type' => $activity->get('type'),
            'url' => $this->modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
            'name' => $resource->get('pagetitle'),
            'summary' => $resource->get('description'),
            'content' => $content,
            'published' => $activity->formatTime($noteDate),
            'sensitive' => $activity->get('sensitive'),
        ];
        if ($lang) {
            $object['contentMap'] = [
                $lang => $content,
            ];
        }
        if ($activity->get('inReplyTo')) {
            $object['inReplyTo'] = $activity->get('inReplyTo');
        }
        if ($this->hasCollections($activity)) {
            $object = array_merge($object, $this->collections($activity, $owner));
        }
        // the ap_resource hashtags merge into the content-parsed tags,
        // deduped by the lowercased tag; the parsed tags keep their place
        // and shape
        $tags = $mentions['tags'];
        $rowTags = $this->resourceTags($resource);
        if ($rowTags !== []) {
            $siteUrl = rtrim($this->siteUrl(), '/');
            $known = [];
            foreach ($tags as $tag) {
                if (is_array($tag) && ($tag['type'] ?? null) === 'Hashtag' && is_string($tag['name'] ?? null)) {
                    $known[mb_strtolower(ltrim($tag['name'], '#'), 'UTF-8')] = true;
                }
            }
            foreach ($rowTags as $tag) {
                $key = mb_strtolower($tag, 'UTF-8');
                if (isset($known[$key])) {
                    continue;
                }
                $known[$key] = true;
                $tags[] = ['type' => 'Hashtag', 'name' => '#' . $tag, 'href' => $siteUrl . '?tag=' . $tag];
            }
        }
        if ($tags !== []) {
            $object['tag'] = $tags;
        }

        return $object;
    }

    /**
     * The hashtags of a raw comma list as clean tags: entries split on
     * commas, '#' prefixes stripped, trimmed of whitespace and of stray
     * punctuation (HASHTAG_TRIM), and only entries shaped like a hashtag
     * are stored (HASHTAG_SHAPE — unicode letters, numbers or underscore,
     * single hyphens inside only), deduped case-insensitively, capped at HASHTAG_MAX_TAGS
     * entries of at most HASHTAG_MAX_LENGTH characters (the cut never
     * leaves a trailing hyphen). The one sanitizer of the ap_resource
     * hashtags field, applied at WRITE time (the tab's POST and the TV
     * migration): the field holds valid hashtag-shaped tags only, so a
     * stray `webdev.` federates as `#webdev`, not as the invalid `#webdev.`.
     */
    public static function parseHashtags(?string $raw): array
    {
        $tags = [];
        foreach (explode(',', (string)$raw) as $entry) {
            $tag = trim(ltrim(trim($entry), '#'), self::HASHTAG_TRIM);
            if ($tag === '' || preg_match('~\s~u', $tag) || !preg_match(self::HASHTAG_SHAPE, $tag)) {
                continue;
            }
            if (mb_strlen($tag) > self::HASHTAG_MAX_LENGTH) {
                $tag = rtrim(mb_substr($tag, 0, self::HASHTAG_MAX_LENGTH), '-');
            }
            $key = mb_strtolower($tag, 'UTF-8');
            if (isset($tags[$key])) {
                continue;
            }
            $tags[$key] = $tag;
            if (count($tags) >= self::HASHTAG_MAX_TAGS) {
                break;
            }
        }
        return array_values($tags);
    }

    /**
     * Decode the stored hashtags column of an ap_resource row into clean
     * tags, an empty list for a missing or broken value. Defense in depth:
     * the shape was enforced at write time, but rows written before the
     * rule existed (the TV migration carried `["webdev."]` over) become
     * inert here — invalid-shaped entries are dropped at read time with no
     * migration needed, and a broken store must never break a post.
     */
    public static function decodeTags(?string $json): array
    {
        $decoded = $json !== null && $json !== '' ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $tags = [];
        foreach ($decoded as $tag) {
            if (is_string($tag) && preg_match(self::HASHTAG_SHAPE, $tag) === 1) {
                $tags[] = $tag;
            }
        }
        return $tags;
    }

    /**
     * The content signature of a resource: a hash over exactly the inputs
     * that change the federated object — title, generated note content,
     * permalink/alias url, audience level, the stored hashtags and the
     * sensitive flag. Derived from the inputs the builder consumes, never
     * from the built JSON, so volatile timestamps (updated, editedon) and
     * activity ids never leak into the hash.
     *
     * The publish plugin compares it with the newest Create/Update row of
     * the resource to suppress a no-op Update; the Create/Update rows store
     * it so the next save can compare again.
     *
     * @param string[] $tags the clean hashtags of the resource's ap_resource row
     */
    public function contentSignature(modResource $resource, string $audience, array $tags = [], bool $sensitive = false): string
    {
        // a volatile input that cannot be computed hashes as empty: the save
        // must never break because of the signature
        try {
            $content = $resource->parseContent();
        } catch (Throwable) {
            $content = '';
        }
        try {
            $url = (string)$this->modx->makeUrl((int)$resource->get('id'), (string)$resource->get('context_key'), '', 'full');
        } catch (Throwable) {
            $url = '';
        }
        return md5(implode("\n", [
            'v1',
            (string)$resource->get('pagetitle'),
            $content,
            $url,
            $audience,
            implode(',', $tags),
            $sensitive ? 'sensitive' : 'plain',
        ]));
    }

    /**
     * Load the ap_resource hashtags of a set of activities with one query
     * for a whole page of posts, the same per-page batching shape as the
     * canonical-id map.
     *
     * @param Activity[] $activities
     */
    public function primeResourceTags(array $activities): void
    {
        $resources = [];
        foreach ($activities as $activity) {
            $resource = (int)$activity->get('resource');
            if ($resource > 0 && !isset($this->tagsLoaded[$resource])) {
                $resources[$resource] = $resource;
            }
        }
        if ($resources === []) {
            return;
        }
        $this->loadResourceTags(array_values($resources));
    }

    /**
     * The clean hashtags of a resource's ap_resource row, an empty list when
     * the resource has no row. One query per post when the page was not
     * primed.
     */
    private function resourceTags(modResource $resource): array
    {
        $resourceId = (int)$resource->get('id');
        if (!isset($this->tagsLoaded[$resourceId])) {
            $this->loadResourceTags([$resourceId]);
        }
        return $this->tagCache[$resourceId] ?? [];
    }

    /**
     * The ap_resource rows of the given resources in one query.
     *
     * @param int[] $resourceIds
     */
    private function loadResourceTags(array $resourceIds): void
    {
        if ($resourceIds === []) {
            return;
        }
        foreach ($resourceIds as $resourceId) {
            $this->tagsLoaded[$resourceId] = true;
        }
        try {
            $c = $this->modx->newQuery(ResourceData::class);
            $c->where(['resource:IN' => $resourceIds]);
            foreach ($this->modx->getIterator(ResourceData::class, $c) as $row) {
                $resourceId = (int)$row->get('resource');
                $this->tagCache[$resourceId] = self::decodeTags((string)$row->get('hashtags'));
            }
        } catch (Throwable) {
            // a missing ap_resource table or a broken query leaves the tags empty
        }
    }

    /**
     * Load the reply, like and share counts of a set of posts with one query.
     * Building a page of objects without priming costs one query per post.
     *
     * @param Activity[] $activities
     */
    public function primeCounts(array $activities, string $owner): void
    {
        $this->primeCanonicalIds($activities);
        $uris = [];
        $resources = [];
        foreach ($activities as $activity) {
            if (!$this->hasCollections($activity)) {
                continue;
            }
            $uri = $this->canonicalUri($activity, $owner);
            $uris[$uri] = $uri;
            $resources[$uri] = (int)$activity->get('resource');
        }
        if ($uris === []) {
            return;
        }
        $this->countCache = array_merge(
            $this->countCache,
            $this->counts->forPosts(array_values($uris), $resources)
        );
    }

    /**
     * The reply, like and share collections of a published post.
     */
    private function collections(Activity $activity, string $owner): array
    {
        $uri = $this->canonicalUri($activity, $owner);
        if (!isset($this->countCache[$uri])) {
            $this->countCache = array_merge(
                $this->countCache,
                $this->counts->forPosts([$uri], [$uri => (int)$activity->get('resource')])
            );
        }
        $counts = $this->countCache[$uri] ?? ['replies' => 0, 'likes' => 0, 'shares' => 0];

        $collections = [];
        foreach (self::COLLECTIONS as $collection) {
            $collections[$collection] = [
                'type' => 'Collection',
                'totalItems' => $counts[$collection],
                'first' => $uri . '/' . $collection,
            ];
        }
        return $collections;
    }

    /**
     * Only a published post exposes the collections, a tombstone does not.
     */
    private function hasCollections(Activity $activity): bool
    {
        return in_array($activity->get('action'), [self::ACTION_CREATE, self::ACTION_UPDATE], true);
    }

    private function getMentions(): Mentions
    {
        return $this->mentions ??= new Mentions($this->modx);
    }

    private function siteUrl(): string
    {
        return (string)$this->modx->getOption('site_url', null, '');
    }

    /**
     * Decode a stored audience column (JSON array of URIs), falling back to
     * the default addressing when the row has none.
     */
    private function decodeAudience(?string $json, array $default): array
    {
        $decoded = $json !== null && $json !== '' ? json_decode($json, true) : null;
        return is_array($decoded) && $decoded !== [] ? array_values($decoded) : $default;
    }
}
