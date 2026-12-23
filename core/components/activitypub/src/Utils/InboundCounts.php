<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Inbound;
use MODX\Revolution\modX;

/**
 * The reply, like and share counts of the local posts, read from the stored
 * inbound activities.
 *
 * A post target is a MODX resource or a standalone status (exactly one, see
 * Service::singleTarget()). A reply names the post it answers in its
 * inReplyTo, so it is counted by the target it resolved to; a like and a
 * share name the post they target, so they are counted by that URI as well.
 *
 * A grouped query provides the initial totals; candidate and legacy rows
 * are checked against moderation before the totals are returned.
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
     * @param string[] $postUris the canonical URI of every post
     * @param array<string,int> $resources the resource of every post, keyed by its URI (0 for a status)
     * @param array<string,int> $statuses the status of every post, keyed by its URI (0 for a resource)
     *
     * @return array<string, array{replies:int,likes:int,shares:int}> the counts of every post URI
     */
    public function forPosts(array $postUris, array $resources, array $statuses = []): array
    {
        $counts = [];
        foreach ($postUris as $uri) {
            $counts[$uri] = ['replies' => 0, 'likes' => 0, 'shares' => 0];
        }
        if ($postUris === []) {
            return $counts;
        }
        $moderation = new InboundModeration($this->modx);
        if (!$moderation->isReady()) {
            return $counts;
        }

        $resourceIds = [];
        foreach ($resources as $resourceId) {
            $resourceId = (int)$resourceId;
            if ($resourceId > 0) {
                $resourceIds[$resourceId] = $resourceId;
            }
        }
        $statusIds = [];
        foreach ($statuses as $statusId) {
            $statusId = (int)$statusId;
            if ($statusId > 0) {
                $statusIds[$statusId] = $statusId;
            }
        }
        $resourceIds = array_values($resourceIds);
        $statusIds = array_values($statusIds);

        $conditions = ['type:IN' => self::TYPES];
        if ($resourceIds === [] && $statusIds === []) {
            $conditions['target:IN'] = array_values($postUris);
        } else {
            $target = [];
            if ($resourceIds !== []) {
                $target['resource:IN'] = $resourceIds;
            }
            if ($statusIds !== []) {
                $target[$resourceIds === [] ? 'status:IN' : 'OR:status:IN'] = $statusIds;
            }
            $target['OR:target:IN'] = array_values($postUris);
            // the nested group keeps the ORs inside the parentheses
            $conditions[] = $target;
        }

        $c = $this->modx->newQuery(Inbound::class);
        $c->where($conditions, 'AND');
        $candidates = clone $c;
        $c->groupby('resource, status, type, target');
        $c->select([
            'resource' => 'resource',
            'status' => 'status',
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
        $groupedTotal = 0;
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $groupedTotal += (int)$row['total'];
            $this->addRow($counts, $row, $postUris, $resources, $statuses);
        }

        try {
            $moderation->preloadOwners($resourceIds, $statusIds);
            $candidateTotal = 0;
            $seen = [];
            foreach ($this->modx->getIterator(Inbound::class, $candidates) as $inbound) {
                $candidateTotal++;
                $seen[(int)$inbound->get('id')] = true;
                foreach ($postUris as $uri) {
                    $resource = (int)($resources[$uri] ?? 0);
                    $status = (int)($statuses[$uri] ?? 0);
                    $owner = $moderation->ownerId($resource, $status);
                    if ($owner > 0 && $moderation->matches($inbound, $resource, $status) && $moderation->visible($inbound, $owner)) {
                        continue;
                    }
                    $this->addRow($counts, [
                        'type' => $inbound->get('type'),
                        'target' => $inbound->get('target'),
                        'resource' => $inbound->get('resource'),
                        'status' => $inbound->get('status'),
                        'total' => -1,
                    ], [$uri], $resources, $statuses);
                }
            }
            if ($candidateTotal !== $groupedTotal) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: inbound count and moderation scan disagree.');
                return array_fill_keys($postUris, ['replies' => 0, 'likes' => 0, 'shares' => 0]);
            }
            $legacy = $moderation->unlinkedQuery(self::TYPES);
            foreach ($this->modx->getIterator(Inbound::class, $legacy) as $inbound) {
                foreach ($postUris as $uri) {
                    if (isset($seen[(int)$inbound->get('id')]) && (string)$inbound->get('target') === $uri) {
                        continue;
                    }
                    $resource = (int)($resources[$uri] ?? 0);
                    $status = (int)($statuses[$uri] ?? 0);
                    $owner = $moderation->ownerId($resource, $status);
                    if ($owner > 0 && $moderation->matches($inbound, $resource, $status) && $moderation->visible($inbound, $owner)) {
                        $column = match ((string)$inbound->get('type')) {
                            'Create' => 'replies',
                            'Like' => 'likes',
                            'Announce' => 'shares',
                            default => null,
                        };
                        if ($column !== null) {
                            $counts[$uri][$column]++;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to moderate inbound counts: ' . $e->getMessage());
            return array_fill_keys($postUris, ['replies' => 0, 'likes' => 0, 'shares' => 0]);
        }

        return $counts;
    }

    /**
     * Add one grouped row to the counts of every post it belongs to.
     *
     * A row is about a post when it carries that post's resource or status id,
     * or when its target is the canonical post URI. The id match keeps rows
     * stored against an alias or before the targets were normalized counted.
     *
     * @param array<string, array{replies:int,likes:int,shares:int}> $counts
     * @param array $row the grouped row
     * @param string[] $postUris
     * @param array<string,int> $resources
     * @param array<string,int> $statuses
     */
    private function addRow(array &$counts, array $row, array $postUris, array $resources, array $statuses = []): void
    {
        $type = (string)($row['type'] ?? '');
        $target = (string)($row['target'] ?? '');
        $resource = $row['resource'] === null ? 0 : (int)$row['resource'];
        $status = $row['status'] === null ? 0 : (int)$row['status'];
        $total = (int)($row['total'] ?? 0);
        if ($total === 0) {
            return;
        }
        foreach ($postUris as $uri) {
            $postResource = (int)($resources[$uri] ?? 0);
            $postStatus = (int)($statuses[$uri] ?? 0);
            $local = ($postResource > 0 && $resource === $postResource)
                || ($postStatus > 0 && $status === $postStatus);
            if (!$local && $target !== $uri) {
                continue;
            }
            match ($type) {
                'Create' => $counts[$uri]['replies'] += $total,
                'Like' => $counts[$uri]['likes'] += $total,
                'Announce' => $counts[$uri]['shares'] += $total,
                default => null,
            };
        }
    }
}
