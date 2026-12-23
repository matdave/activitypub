<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

/**
 * The replies, likes and boosts of one local post, behind the
 * activitypubInteractions snippet.
 *
 * When the post owner has a linked Mastodon account and the post was
 * cross-posted, the interactions are those of the Mastodon copy, read
 * through the API and cached. Otherwise (and whenever the API cannot be
 * read) they are the local inbound activities, after moderation: held
 * replies, mutes and blocked terms hide a reply exactly as they hide it
 * from the federated collections. Mutes and blocked terms apply to the
 * Mastodon replies too.
 *
 * A post that is not public or unlisted, not approved (outbound approval)
 * or retracted has no interactions to show.
 */
final class PostInteractions
{
    private const TOTALS_TPL = '<div class="activitypub-interactions">'
        . '<span class="replies">[[+replies]] replies</span> · <span class="likes">[[+likes]] likes</span> · <span class="shares">[[+shares]] boosts</span>'
        . '</div>';

    private const COMMENT_TPL = '<div class="activitypub-comment">'
        . '<header><a href="[[+author_url]]" rel="nofollow noopener ugc">[[+author_name]]</a> <small>[[+author_handle]]</small> · <a href="[[+url]]" rel="nofollow noopener ugc"><time datetime="[[+published]]">[[+date]]</time></a></header>'
        . '<div class="activitypub-comment-content">[[+content]]</div>'
        . '</div>';

    private ?MastodonInteractions $mastodon = null;
    private string $dateFormat = 'Y-m-d H:i';

    public function __construct(private modX $modx, private Service $service)
    {
    }

    public static function defaultTotalsTpl(): string
    {
        return self::TOTALS_TPL;
    }

    public static function defaultCommentTpl(): string
    {
        return self::COMMENT_TPL;
    }

    /**
     * @param array<string, mixed> $options post, resource, status, limit,
     *        offset, sortDir, cacheTime, useMastodon, dateFormat
     * @return array{found: bool, totals: array<string, mixed>, total: int, comments: list<array<string, mixed>>}
     */
    public function read(array $options): array
    {
        $empty = ['found' => false, 'totals' => ['replies' => 0, 'likes' => 0, 'shares' => 0, 'source' => 'local', 'post_uri' => '', 'mastodon_url' => ''], 'total' => 0, 'comments' => []];
        $this->dateFormat = trim((string)($options['dateFormat'] ?? '')) ?: 'Y-m-d H:i';
        if (!empty($options['useMastodon'] ?? true)) {
            $this->mastodon = new MastodonInteractions($this->modx, $this->service, (int)($options['cacheTime'] ?? 300));
        }

        $row = $this->postRow((int)($options['post'] ?? 0), (int)($options['resource'] ?? 0), (int)($options['status'] ?? 0));
        if ($row === null) {
            return $empty;
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => (int)$row->get('actor')]);
        if (!$actor instanceof Actor || $actor->get('deletedon')) {
            return $empty;
        }
        $owner = $this->service->ownerUri($actor);
        $resource = (int)$row->get('resource');
        $status = (int)$row->get('status');
        $postUri = (new ActivityBuilder($this->modx))->canonicalUri($row, $owner);

        $totals = ['source' => 'local', 'post_uri' => $postUri, 'mastodon_url' => ''];
        $comments = null;
        $copy = $this->mastodon?->copyFor((int)$actor->get('id'), $resource, $status);
        if ($copy !== null) {
            $counts = $this->mastodon->counts($copy);
            if ($counts !== null) {
                $totals = ['replies' => $counts['replies'], 'likes' => $counts['likes'], 'shares' => $counts['shares'],
                    'source' => 'mastodon', 'post_uri' => $postUri, 'mastodon_url' => $counts['url']];
                $replies = $this->mastodon->replies($copy);
                $comments = $replies === null ? null : $this->mastodonComments($replies, (int)$actor->get('id'), $copy['host']);
            }
        }
        if ($totals['source'] === 'local') {
            $local = (new InboundCounts($this->modx))->forPosts([$postUri], [$postUri => $resource], [$postUri => $status]);
            $totals += $local[$postUri] ?? ['replies' => 0, 'likes' => 0, 'shares' => 0];
        }
        if ($comments === null) {
            $comments = $this->localComments($resource, $status, (int)$actor->get('id'));
        }
        if (strtoupper((string)($options['sortDir'] ?? 'ASC')) === 'DESC') {
            $comments = array_reverse($comments);
        }
        $limit = max(0, (int)($options['limit'] ?? 0));
        $offset = max(0, (int)($options['offset'] ?? 0));
        $page = $limit > 0 ? array_slice($comments, $offset, $limit) : array_slice($comments, $offset);
        return ['found' => true, 'totals' => $totals, 'total' => count($comments), 'comments' => array_values($page)];
    }

    /**
     * The canonical Create row of the post, null when it is not visible on
     * a public page.
     */
    private function postRow(int $post, int $resource, int $status): ?Activity
    {
        if ($post > 0) {
            $given = $this->modx->getObject(Activity::class, ['id' => $post]);
            if (!$given instanceof Activity) {
                return null;
            }
            $resource = (int)$given->get('resource');
            $status = (int)$given->get('status');
        }
        if ($status <= 0 && $resource <= 0) {
            return null;
        }
        $rows = iterator_to_array($this->modx->getIterator(Activity::class, $status > 0 ? ['status' => $status] : ['resource' => $resource]), false);
        $rows = array_values(array_filter($rows, static fn($row): bool => $row instanceof Activity
            && in_array((string)$row->get('action'), [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::ACTION_DELETE], true)));
        $approval = new OutboundApproval($this->modx);
        if ($approval->enabled()) {
            $rows = array_values(array_filter($rows, static fn(Activity $row): bool => !OutboundApproval::gated($row) || OutboundApproval::isApproved($row)));
        }
        $visible = (new Audience($this->modx))->visiblePosts($rows, Audience::VISIBLE);
        if ($visible === []) {
            return null;
        }
        $row = $visible[0]['row'];
        if ($approval->enabled() && $approval->newestApproved($row) === null) {
            return null;
        }
        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function localComments(int $resource, int $status, int $owner): array
    {
        $moderation = new InboundModeration($this->modx);
        if (!$moderation->isReady()) {
            return [];
        }
        $rows = [];
        try {
            $criteria = ['type' => 'Create'] + ($status > 0 ? ['status' => $status] : ['resource' => $resource]);
            foreach ($this->modx->getIterator(Inbound::class, $criteria) as $inbound) {
                $rows[(int)$inbound->get('id')] = $inbound;
            }
            foreach ($this->modx->getIterator(Inbound::class, $moderation->unlinkedQuery(['Create'])) as $inbound) {
                if ($inbound instanceof Inbound && $moderation->matches($inbound, $resource, $status)) {
                    $rows[(int)$inbound->get('id')] = $inbound;
                }
            }
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to read the replies of a post: ' . $e->getMessage());
            return [];
        }
        $comments = [];
        foreach ($rows as $inbound) {
            if (!$inbound instanceof Inbound || !$moderation->visible($inbound, $owner)) {
                continue;
            }
            $payload = json_decode((string)$inbound->get('payload'), true);
            $object = is_array($payload) && is_array($payload['object'] ?? null) ? $payload['object'] : [];
            $authorUri = (string)$inbound->get('actor');
            $author = $this->cachedActor($authorUri);
            $published = is_string($object['published'] ?? null) ? $object['published'] : date(DATE_ATOM, (int)$inbound->get('createdon'));
            $url = is_string($object['url'] ?? null) ? $object['url'] : (is_string($object['id'] ?? null) ? $object['id'] : '');
            $comments[] = $this->comment([
                'source' => 'local',
                'content' => (string)($object['content'] ?? ''),
                'summary' => is_string($object['summary'] ?? null) ? $object['summary'] : '',
                'published' => $published,
                'url' => $url,
                'author_name' => (string)($author['name'] ?? $author['preferredUsername'] ?? ''),
                'author_handle' => self::handle((string)($author['preferredUsername'] ?? ''), $authorUri),
                'author_url' => is_string($author['url'] ?? null) ? $author['url'] : $authorUri,
                'author_avatar' => is_string($author['icon']['url'] ?? null) ? $author['icon']['url'] : '',
                'in_reply_to' => is_string($object['inReplyTo'] ?? null) ? $object['inReplyTo'] : '',
                'sort' => (int)$inbound->get('createdon'),
            ]);
        }
        usort($comments, static fn(array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
        return $comments;
    }

    /**
     * @param list<array<string, mixed>> $replies
     * @return list<array<string, mixed>>
     */
    private function mastodonComments(array $replies, int $owner, string $host): array
    {
        $moderation = new InboundModeration($this->modx);
        $comments = [];
        foreach ($replies as $reply) {
            $account = $reply['account'];
            $uris = array_values(array_filter([$account['uri'] ?? null, $account['url'] ?? null], 'is_string'));
            if (!$moderation->isReady() || $moderation->hidesRemote($owner, $uris, [$reply['content'] ?? null, $reply['spoiler_text'] ?? null])) {
                continue;
            }
            $acct = (string)($account['acct'] ?? $account['username'] ?? '');
            $comments[] = $this->comment([
                'source' => 'mastodon',
                'content' => (string)($reply['content'] ?? ''),
                'summary' => (string)($reply['spoiler_text'] ?? ''),
                'published' => (string)($reply['created_at'] ?? ''),
                'url' => (string)($reply['url'] ?? $reply['uri'] ?? ''),
                'author_name' => (string)(($account['display_name'] ?? '') !== '' ? $account['display_name'] : $acct),
                'author_handle' => $acct === '' ? '' : '@' . (str_contains($acct, '@') ? $acct : $acct . '@' . strtolower($host)),
                'author_url' => (string)($account['url'] ?? ''),
                'author_avatar' => (string)($account['avatar_static'] ?? $account['avatar'] ?? ''),
                'in_reply_to' => (string)($reply['in_reply_to_id'] ?? ''),
                'sort' => null,
            ]);
        }
        return $comments;
    }

    /**
     * The placeholders of one comment; every remote value is made safe.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function comment(array $raw): array
    {
        $timestamp = $raw['published'] !== '' ? strtotime((string)$raw['published']) : false;
        if ($timestamp === false && is_int($raw['sort'])) {
            $timestamp = $raw['sort'];
        }
        return [
            'source' => $raw['source'],
            'content' => SnippetOutput::html((string)$raw['content']),
            'summary' => SnippetOutput::text((string)$raw['summary']),
            'published' => $timestamp === false ? '' : date(DATE_ATOM, $timestamp),
            'timestamp' => $timestamp === false ? 0 : $timestamp,
            'date' => $timestamp === false ? '' : date($this->dateFormat, $timestamp),
            'url' => SnippetOutput::url((string)$raw['url']),
            'author_name' => SnippetOutput::text((string)$raw['author_name']),
            'author_handle' => SnippetOutput::text((string)$raw['author_handle']),
            'author_url' => SnippetOutput::url((string)$raw['author_url']),
            'author_avatar' => SnippetOutput::url((string)$raw['author_avatar']),
            'in_reply_to' => SnippetOutput::text((string)$raw['in_reply_to']),
        ];
    }

    /** The actor document the delivery or verifier already cached, never a fresh fetch. */
    private function cachedActor(string $uri): array
    {
        if ($uri === '') {
            return [];
        }
        try {
            $doc = $this->modx->cacheManager?->get('actors/' . md5($uri), [xPDO::OPT_CACHE_KEY => 'activitypub']);
        } catch (Throwable) {
            $doc = null;
        }
        return is_array($doc) ? $doc : [];
    }

    /** @username@host of a remote actor, from its username or its URI. */
    private static function handle(string $username, string $uri): string
    {
        $host = (string)parse_url($uri, PHP_URL_HOST);
        if ($username === '') {
            $path = trim((string)parse_url($uri, PHP_URL_PATH), '/');
            $username = ltrim((string)basename($path), '@');
        }
        return $username === '' || $host === '' ? '' : '@' . $username . '@' . $host;
    }
}
