<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use Throwable;

/**
 * The front-end list of local posts (statuses) and articles (federated
 * resources), newest first, behind the activitypubPosts snippet.
 *
 * The list is the outbox rule: the posts whose newest row is not a Delete,
 * with their effective audience (public only unless unlisted is asked for),
 * and under outbound approval only approved posts, rendered from their
 * approved snapshot. Every item is the same object the federation serves
 * (ActivityBuilder::buildObject()), so the page and the fediverse agree.
 *
 * Interaction counts come from the Mastodon copy of a post when its owner
 * has a linked account and the post was cross-posted; otherwise (or when
 * the API cannot be read) from the local, moderated inbound activities.
 */
final class PostFeed
{
    public const TYPE_ALL = 'all';
    public const TYPE_POSTS = 'posts';
    public const TYPE_ARTICLES = 'articles';

    private const DEFAULT_TPL = '<article class="activitypub-post activitypub-[[+kind]]">'
        . '<header><a href="[[+actor_url]]">[[+actor_name]]</a> · <time datetime="[[+published]]">[[+date]]</time></header>'
        . '[[+name_html]]<div class="activitypub-content">[[+content]]</div>'
        . '<footer>[[+tags_html]] <span>[[+replies]] replies</span> · <span>[[+likes]] likes</span> · <span>[[+shares]] boosts</span></footer>'
        . '</article>';

    private ActivityBuilder $builder;
    private ?MastodonInteractions $mastodon = null;
    /** @var array<int, Actor|null> */
    private array $actors = [];
    private string $dateFormat = 'Y-m-d';

    public function __construct(private modX $modx, private Service $service, ?ActivityBuilder $builder = null)
    {
        $this->builder = $builder ?? new ActivityBuilder($modx);
    }

    /**
     * @param array<string, mixed> $options limit, offset, type, actor, tag,
     *        sortDir, includeUnlisted, cacheTime, useMastodon, dateFormat
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function items(array $options): array
    {
        $limit = max(0, (int)($options['limit'] ?? 10));
        $offset = max(0, (int)($options['offset'] ?? 0));
        $type = in_array($options['type'] ?? '', [self::TYPE_POSTS, self::TYPE_ARTICLES], true) ? $options['type'] : self::TYPE_ALL;
        $tag = self::normalizeTag((string)($options['tag'] ?? ''));
        $audiences = !empty($options['includeUnlisted']) ? Audience::VISIBLE : [Service::AUDIENCE_PUBLIC];
        $this->dateFormat = trim((string)($options['dateFormat'] ?? '')) ?: 'Y-m-d';
        if (!empty($options['useMastodon'] ?? true)) {
            $this->mastodon = new MastodonInteractions($this->modx, $this->service, (int)($options['cacheTime'] ?? 300));
        }

        $actorId = null;
        $actorFilter = trim((string)($options['actor'] ?? ''));
        if ($actorFilter !== '') {
            $actor = ctype_digit($actorFilter)
                ? $this->modx->getObject(Actor::class, ['id' => (int)$actorFilter])
                : $this->modx->getObject(Actor::class, ['username' => $actorFilter]);
            if (!$actor instanceof Actor) {
                return ['total' => 0, 'items' => []];
            }
            $actorId = (int)$actor->get('id');
        }

        $candidates = $this->candidates($actorId, $type, $audiences);
        if (strtoupper((string)($options['sortDir'] ?? 'DESC')) === 'ASC') {
            $candidates = array_reverse($candidates);
        }

        if ($tag !== '') {
            // the tags of a post are only known once it is rendered (the
            // content hashtags and the resource tab): render, then filter
            $objects = [];
            foreach ($candidates as $post) {
                $object = $this->object($post['row']);
                if ($object !== null && in_array($tag, self::tagsOf($object), true)) {
                    $objects[] = [$post, $object];
                }
            }
            $page = $limit > 0 ? array_slice($objects, $offset, $limit) : array_slice($objects, $offset);
            $items = [];
            foreach ($page as [$post, $object]) {
                $items[] = $this->item($post, $object);
            }
            return ['total' => count($objects), 'items' => $items];
        }

        $page = $limit > 0 ? array_slice($candidates, $offset, $limit) : array_slice($candidates, $offset);
        $rows = array_column($page, 'row');
        $owners = [];
        foreach ($rows as $row) {
            $actor = $this->actor((int)$row->get('actor'));
            if ($actor !== null) {
                $owners[(int)$row->get('actor')] = $this->service->ownerUri($actor);
            }
        }
        $this->builder->primeCanonicalIds($rows);
        $this->builder->primeResourceTags($rows);
        foreach (array_unique($owners) as $owner) {
            $this->builder->primeCounts(array_values(array_filter($rows, fn(Activity $row) => ($owners[(int)$row->get('actor')] ?? null) === $owner)), $owner);
        }
        $items = [];
        foreach ($page as $post) {
            $object = $this->object($post['row']);
            if ($object !== null) {
                $items[] = $this->item($post, $object);
            }
        }
        return ['total' => count($candidates), 'items' => $items];
    }

    /** The built-in markup of an item. */
    public static function defaultTpl(): string
    {
        return self::DEFAULT_TPL;
    }

    /** A tag as compared: no leading #, lower case, trimmed. */
    public static function normalizeTag(string $tag): string
    {
        return mb_strtolower(trim(ltrim(trim($tag), '#')), 'UTF-8');
    }

    /**
     * The visible posts, newest first.
     *
     * @param string[] $audiences
     * @return list<array{row: Activity, audience: string}>
     */
    private function candidates(?int $actorId, string $type, array $audiences): array
    {
        $where = ['action:IN' => [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::ACTION_DELETE]];
        if ($actorId !== null) {
            $where['actor'] = $actorId;
        }
        $c = $this->modx->newQuery(Activity::class);
        $c->where($where);
        $rows = iterator_to_array($this->modx->getIterator(Activity::class, $c), false);
        $approval = new OutboundApproval($this->modx);
        if ($approval->enabled()) {
            $rows = array_filter($rows, static fn(Activity $row): bool => !OutboundApproval::gated($row) || OutboundApproval::isApproved($row));
        }
        $posts = [];
        foreach ((new Audience($this->modx))->visiblePosts($rows, $audiences) as $post) {
            $row = $post['row'];
            $isStatus = (int)$row->get('status') > 0;
            if (($type === self::TYPE_POSTS && !$isStatus) || ($type === self::TYPE_ARTICLES && $isStatus)) {
                continue;
            }
            if ($approval->enabled() && $approval->newestApproved($row) === null) {
                continue;
            }
            $actor = $this->actor((int)$row->get('actor'));
            if ($actor === null || $actor->get('deletedon')) {
                continue;
            }
            $posts[] = $post;
        }
        return $posts;
    }

    /**
     * The served object of a post, null for a tombstone. Rendering a
     * resource replaces the current MODX resource; the page that runs the
     * snippet gets its own back afterwards.
     */
    private function object(Activity $row): ?array
    {
        $actor = $this->actor((int)$row->get('actor'));
        if ($actor === null) {
            return null;
        }
        $saved = [$this->modx->resource ?? null, $this->modx->resourceIdentifier ?? null, $this->modx->elementCache ?? []];
        try {
            $object = $this->builder->buildObject($row, $this->service->ownerUri($actor));
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to render the post ' . $row->get('id') . ': ' . $e->getMessage());
            $object = null;
        } finally {
            [$this->modx->resource, $this->modx->resourceIdentifier, $this->modx->elementCache] = $saved;
        }
        if (!is_array($object) || ($object['type'] ?? '') === ActivityBuilder::TOMBSTONE_TYPE || !array_key_exists('content', $object)) {
            return null;
        }
        return $object;
    }

    /**
     * The placeholders of one item.
     *
     * @param array{row: Activity, audience: string} $post
     * @return array<string, mixed>
     */
    private function item(array $post, array $object): array
    {
        $row = $post['row'];
        $actor = $this->actor((int)$row->get('actor'));
        $resource = (int)$row->get('resource');
        $status = (int)$row->get('status');
        $counts = [
            'replies' => (int)($object['replies']['totalItems'] ?? 0),
            'likes' => (int)($object['likes']['totalItems'] ?? 0),
            'shares' => (int)($object['shares']['totalItems'] ?? 0),
        ];
        $source = 'local';
        $mastodonUrl = '';
        $copy = $this->mastodon?->copyFor((int)$row->get('actor'), $resource, $status);
        if ($copy !== null) {
            $remote = $this->mastodon->counts($copy);
            if ($remote !== null) {
                $counts = ['replies' => $remote['replies'], 'likes' => $remote['likes'], 'shares' => $remote['shares']];
                $source = 'mastodon';
                $mastodonUrl = $remote['url'];
            }
        }
        $tags = self::tagNames($object);
        $tagLinks = [];
        foreach ($object['tag'] ?? [] as $tag) {
            if (is_array($tag) && ($tag['type'] ?? '') === 'Hashtag' && is_string($tag['name'] ?? null)) {
                $tagLinks[] = '<a class="hashtag" rel="tag" href="'
                    . htmlspecialchars(HashtagUrl::for($this->modx, (string)$this->modx->getOption('site_url', null, ''), ltrim($tag['name'], '#'), true), ENT_QUOTES, 'UTF-8')
                    . '">' . htmlspecialchars($tag['name'], ENT_QUOTES, 'UTF-8') . '</a>';
            }
        }
        $published = (string)($object['published'] ?? '');
        $timestamp = $published !== '' ? strtotime($published) : false;
        $name = (string)($object['name'] ?? '');
        $owner = $actor !== null ? $this->service->ownerUri($actor) : '';
        return [
            'id' => (string)($object['id'] ?? ''),
            'activity_id' => (int)$this->builder->canonicalId($row),
            'kind' => $status > 0 ? 'post' : 'article',
            'resource' => $resource,
            'status' => $status,
            'url' => (string)($object['url'] ?? ''),
            'link' => (string)($object['url'] ?? $mastodonUrl),
            'name' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
            'name_html' => $name !== '' ? '<h2>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</h2>' : '',
            'summary' => htmlspecialchars((string)($object['summary'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'content' => (string)($object['content'] ?? ''),
            'published' => $published,
            'timestamp' => $timestamp === false ? 0 : $timestamp,
            'date' => $timestamp === false ? '' : date($this->dateFormat, $timestamp),
            'sensitive' => !empty($object['sensitive']) ? 1 : 0,
            'audience' => $post['audience'],
            'tags' => implode(',', $tags),
            'tags_html' => implode(' ', $tagLinks),
            'actor_username' => $actor !== null ? (string)$actor->get('username') : '',
            'actor_name' => htmlspecialchars($actor !== null ? (string)($actor->get('fullname') ?: $actor->get('username')) : '', ENT_QUOTES, 'UTF-8'),
            'actor_url' => $actor !== null && (string)$actor->get('profile') !== '' ? (string)$actor->get('profile') : $owner,
            'actor_uri' => $owner,
            'replies' => $counts['replies'],
            'likes' => $counts['likes'],
            'shares' => $counts['shares'],
            'interactions_source' => $source,
            'mastodon_url' => $mastodonUrl,
        ];
    }

    /** @return string[] the normalized hashtags of an object */
    private static function tagsOf(array $object): array
    {
        return array_map([self::class, 'normalizeTag'], self::tagNames($object));
    }

    /** @return string[] the hashtag names of an object, without # */
    private static function tagNames(array $object): array
    {
        $names = [];
        foreach ($object['tag'] ?? [] as $tag) {
            if (is_array($tag) && ($tag['type'] ?? '') === 'Hashtag' && is_string($tag['name'] ?? null)) {
                $names[] = ltrim($tag['name'], '#');
            }
        }
        return $names;
    }

    private function actor(int $id): ?Actor
    {
        if (!array_key_exists($id, $this->actors)) {
            $actor = $id > 0 ? $this->modx->getObject(Actor::class, ['id' => $id]) : null;
            $this->actors[$id] = $actor instanceof Actor ? $actor : null;
        }
        return $this->actors[$id];
    }
}
