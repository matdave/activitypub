<?php
/**
 * activitypubPosts — a list of the local posts (statuses) and articles
 * (federated resources), ordered by date. getPage compatible.
 *
 * Properties:
 *   limit            items per page, 0 for all (default 10)
 *   offset           items to skip (default 0)
 *   totalVar         the placeholder that receives the total (default total)
 *   type             all, posts or articles (default all)
 *   actor            an actor username or id, empty for every actor
 *   tagVar           the GET parameter of the hashtag filter (default tag)
 *   tag              a fixed hashtag filter; overrides the GET parameter
 *   sortDir          DESC (newest first, default) or ASC
 *   includeUnlisted  also list unlisted posts (default 0)
 *   tpl              the tpl of every item: a chunk name or "@INLINE ..."
 *   tplPost          the tpl of a post (status); falls back to tpl
 *   tplArticle       the tpl of an article (resource); falls back to tpl
 *   outputSeparator  between items (default a newline)
 *   toPlaceholder    set the output to this placeholder instead of returning it
 *   useMastodon      read the counts of cross-posted items from Mastodon (default 1)
 *   cacheTime        seconds the Mastodon reads are cached (default 300)
 *   dateFormat       PHP date() format of [[+date]] (default Y-m-d)
 *
 * Item placeholders: idx, id, activity_id, kind (post|article), resource,
 * status, url, link, name, name_html, summary, content, published,
 * timestamp, date, sensitive, audience, tags, tags_html, actor_username,
 * actor_name, actor_url, actor_uri, replies, likes, shares,
 * interactions_source (local|mastodon), mastodon_url.
 *
 * @var modX $modx
 * @var array $scriptProperties
 */

if (!$modx->services->has('activitypub')) {
    return '';
}
$service = $modx->services->get('activitypub');
if (!$service instanceof \MatDave\ActivityPub\Service) {
    return '';
}

$scriptProperties = is_array($scriptProperties ?? null) ? $scriptProperties : [];
$property = static function (string $name, $default) use ($scriptProperties) {
    $value = $scriptProperties[$name] ?? null;
    return $value === null || $value === '' ? $default : $value;
};

$tagVar = (string)$property('tagVar', 'tag');
$tag = (string)$property('tag', '');
if ($tag === '' && $tagVar !== '' && isset($_GET[$tagVar]) && is_string($_GET[$tagVar])) {
    $tag = $_GET[$tagVar];
}

$feed = new \MatDave\ActivityPub\Utils\PostFeed($modx, $service);
$result = $feed->items([
    'limit' => (int)$property('limit', 10),
    'offset' => (int)$property('offset', 0),
    'type' => (string)$property('type', 'all'),
    'actor' => (string)$property('actor', ''),
    'tag' => mb_substr($tag, 0, 100),
    'sortDir' => (string)$property('sortDir', 'DESC'),
    'includeUnlisted' => (bool)(int)$property('includeUnlisted', 0),
    'useMastodon' => (bool)(int)$property('useMastodon', 1),
    'cacheTime' => (int)$property('cacheTime', 300),
    'dateFormat' => (string)$property('dateFormat', 'Y-m-d'),
]);

$modx->setPlaceholder((string)$property('totalVar', 'total'), $result['total']);

$render = new \MatDave\ActivityPub\Utils\SnippetOutput($modx);
$tpl = (string)$property('tpl', '');
$tpls = [
    'post' => (string)$property('tplPost', $tpl),
    'article' => (string)$property('tplArticle', $tpl),
];
$output = [];
$idx = (int)$property('offset', 0);
foreach ($result['items'] as $item) {
    $item['idx'] = ++$idx;
    $output[] = $render->render($tpls[$item['kind']] ?? $tpl, $item, \MatDave\ActivityPub\Utils\PostFeed::defaultTpl());
}
$output = implode((string)($scriptProperties['outputSeparator'] ?? "\n"), $output);

$toPlaceholder = (string)$property('toPlaceholder', '');
if ($toPlaceholder !== '') {
    $modx->setPlaceholder($toPlaceholder, $output);
    return '';
}
return $output;
