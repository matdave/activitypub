<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Inbound;
use MODX\Revolution\modX;

/**
 * The reply, like and share counts of the local posts, read from the stored
 * inbound activities.
 *
 * The counts of a whole page of posts come from a single grouped query, so
 * building a page of objects never costs a query per post.
 */
class InboundCounts
{
    /** The inbound activity types the post collections are made of */
    public const TYPES = ['Create', 'Like', 'Announce'];

    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Count the replies, likes and shares of every given post.
     *
     * A reply names the post it answers in its inReplyTo, so it is counted by
     * the resource it resolved to; a like and a share name the post they
     * target, so they are counted by that URI.
     *
     * @param string[] $postUris the canonical URI of every post
     * @param array<string,int> $resources the resource of every post, keyed by its URI
     *
     * @return array<string, array{replies:int,likes:int,shares:int}> the counts of every post URI
     */
    public function forPosts(array $postUris, array $resources): array
    {
        $counts = [];
        foreach ($postUris as $uri) {
            $counts[$uri] = ['replies' => 0, 'likes' => 0, 'shares' => 0];
        }
        if ($postUris === []) {
            return $counts;
        }

        $resourceIds = [];
        foreach ($resources as $resourceId) {
            $resourceId = (int)$resourceId;
            if ($resourceId > 0) {
                $resourceIds[$resourceId] = $resourceId;
            }
        }
        $resourceIds = array_values($resourceIds);

        $conditions = ['type:IN' => self::TYPES];
        if ($resourceIds === []) {
            $conditions['target:IN'] = array_values($postUris);
        } else {
            // the nested group keeps the OR inside the parentheses
            $conditions[] = ['resource:IN' => $resourceIds, 'OR:target:IN' => array_values($postUris)];
        }

        $c = $this->modx->newQuery(Inbound::class);
        $c->where($conditions, 'AND');
        $c->groupby('resource, type, target');
        $c->select([
            'resource' => 'resource',
            'type' => 'type',
            'target' => 'target',
            'total' => 'COUNT(*)',
        ]);
        // xPDOQuery::prepare() returns the prepared statement; the public
        // $stmt property is not part of its contract.
        $stmt = $c->prepare();
        if (!is_object($stmt)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to prepare the inbound activity counts query.');
            return $counts;
        }
        if (!$stmt->execute()) {
            $error = method_exists($stmt, 'errorInfo') ? $stmt->errorInfo() : null;
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                'ActivityPub: unable to execute the inbound activity counts query.' . ($error ? ' ' . print_r($error, true) : '')
            );
            return $counts;
        }
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $this->addRow($counts, $row, $postUris, $resources);
        }

        return $counts;
    }

    /**
     * Add one grouped row to the counts of every post it belongs to.
     *
     * A like and a share name the post they target, so they are counted by
     * that URI; the resource they resolved to names the same post, so a row
     * stored before the targets were normalized is counted as well.
     *
     * @param array<string, array{replies:int,likes:int,shares:int}> $counts
     * @param array $row the grouped row
     * @param string[] $postUris
     * @param array<string,int> $resources
     */
    private function addRow(array &$counts, array $row, array $postUris, array $resources): void
    {
        $type = (string)($row['type'] ?? '');
        $target = (string)($row['target'] ?? '');
        $resource = $row['resource'] === null ? null : (int)$row['resource'];
        $total = (int)($row['total'] ?? 0);
        if ($total === 0) {
            return;
        }
        foreach ($postUris as $uri) {
            $postResource = (int)($resources[$uri] ?? 0);
            if ($type === 'Create') {
                if (($postResource > 0 && $resource === $postResource) || $target === $uri) {
                    $counts[$uri]['replies'] += $total;
                }
            } elseif ($type === 'Like' && ($target === $uri || ($postResource > 0 && $resource === $postResource))) {
                $counts[$uri]['likes'] += $total;
            } elseif ($type === 'Announce' && ($target === $uri || ($postResource > 0 && $resource === $postResource))) {
                $counts[$uri]['shares'] += $total;
            }
        }
    }
}
