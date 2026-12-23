<?php
/**
 * activitypubInteractions — the replies, likes and boosts of one local
 * post. getPage compatible: limit, offset and totalVar page the comments.
 *
 * The interactions of a post cross-posted to the owner's linked Mastodon
 * account come from the Mastodon copy (API, cached); otherwise from the
 * moderated local inbound activities.
 *
 * Properties:
 *   post             the post (activity) id; or
 *   status           the status id; or
 *   resource         the resource id (default: the current resource)
 *   limit            comments per page, 0 for all (default 0)
 *   offset           comments to skip (default 0)
 *   totalVar         the placeholder that receives the comment total (default total)
 *   tplTotals        the tpl of the totals: a chunk name or "@INLINE ..."
 *   tplComment       the tpl of one comment
 *   showTotals       render the totals (default 1)
 *   showComments     render the comments (default 1)
 *   sortDir          ASC (thread order, default) or DESC
 *   outputSeparator  between comments (default a newline)
 *   toPlaceholder    set the output to this placeholder instead of returning it
 *   totalsPlaceholder also set the rendered totals to this placeholder
 *   useMastodon      read cross-posted interactions from Mastodon (default 1)
 *   cacheTime        seconds the Mastodon reads are cached (default 300)
 *   dateFormat       PHP date() format of [[+date]] (default Y-m-d H:i)
 *
 * Totals placeholders: replies, likes, shares, comments (the comment total),
 * source (local|mastodon), post_uri, mastodon_url.
 * Comment placeholders: idx, source, content, summary, published, timestamp,
 * date, url, author_name, author_handle, author_url, author_avatar,
 * in_reply_to.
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

$post = (int)$property('post', 0);
$status = (int)$property('status', 0);
$resource = (int)$property('resource', 0);
if ($post <= 0 && $status <= 0 && $resource <= 0 && isset($modx->resource)) {
    $resource = (int)$modx->resource->get('id');
}

$result = (new \MatDave\ActivityPub\Utils\PostInteractions($modx, $service))->read([
    'post' => $post,
    'status' => $status,
    'resource' => $resource,
    'limit' => (int)$property('limit', 0),
    'offset' => (int)$property('offset', 0),
    'sortDir' => (string)$property('sortDir', 'ASC'),
    'useMastodon' => (bool)(int)$property('useMastodon', 1),
    'cacheTime' => (int)$property('cacheTime', 300),
    'dateFormat' => (string)$property('dateFormat', 'Y-m-d H:i'),
]);

$modx->setPlaceholder((string)$property('totalVar', 'total'), $result['total']);
if (!$result['found']) {
    return '';
}

$render = new \MatDave\ActivityPub\Utils\SnippetOutput($modx);
$output = '';
$totals = $render->render(
    (string)$property('tplTotals', ''),
    $result['totals'] + ['comments' => $result['total']],
    \MatDave\ActivityPub\Utils\PostInteractions::defaultTotalsTpl()
);
$totalsPlaceholder = (string)$property('totalsPlaceholder', '');
if ($totalsPlaceholder !== '') {
    $modx->setPlaceholder($totalsPlaceholder, $totals);
}
if ((bool)(int)$property('showTotals', 1)) {
    $output .= $totals;
}
if ((bool)(int)$property('showComments', 1)) {
    $comments = [];
    $idx = (int)$property('offset', 0);
    $tplComment = (string)$property('tplComment', '');
    foreach ($result['comments'] as $comment) {
        $comment['idx'] = ++$idx;
        $comments[] = $render->render($tplComment, $comment, \MatDave\ActivityPub\Utils\PostInteractions::defaultCommentTpl());
    }
    $output .= implode((string)($scriptProperties['outputSeparator'] ?? "\n"), $comments);
}

$toPlaceholder = (string)$property('toPlaceholder', '');
if ($toPlaceholder !== '') {
    $modx->setPlaceholder($toPlaceholder, $output);
    return '';
}
return $output;
