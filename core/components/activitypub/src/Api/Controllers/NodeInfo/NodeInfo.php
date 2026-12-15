<?php

namespace MatDave\ActivityPub\Api\Controllers\NodeInfo;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class NodeInfo extends Restful
{
    protected $contentType = 'application/json';

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->modx->version) {
            $this->modx->getVersionData();
        }
        $version = $this->modx->version['full_version'];
        $nodeName = $this->modx->config['activitypub.nodeName'];
        if (empty($nodeName)) {
            $nodeName = $this->modx->config['site_name'];
        }
        $nodeDescription = $this->modx->config['activitypub.nodeDescription'];
        if (empty($nodeDescription)) {
            $homepage = $this->modx->getObject(
                modResource::class,
                ['id' => $this->modx->config['site_start']]
            );
            if ($homepage) {
                $nodeDescription = $homepage->get('description');
            }
        }
        $localPosts = $this->countLocalPosts();
        $activeMonth = $this->countActiveActors(strtotime('-1 month'));
        $activeHalfyear = $this->countActiveActors(strtotime('-6 month'));
        $nodeInfo = [
            "version" => "2.0",
            "software" => [
                "name" => "modx",
                "version" => $version,
            ],
            "protocols" => [
                "activitypub"
            ],
            "services" => [
                "outbound" => [],
                "inbound" => []
            ],
            "usage" => [
                "users" => [
                    "total" => $this->countActors(),
                    "activeMonth" => $activeMonth,
                    "activeHalfyear" => $activeHalfyear
                ],
                "localPosts" => $localPosts
            ],
            "openRegistration" => false,
            "metadata" => [
                "nodeName" => $nodeName,
                "nodeDescription" => $nodeDescription,
            ]
        ];
        return $this->respondWithItem($request, $nodeInfo);
    }

    /**
     * The distinct local posts an anonymous fetcher can see: the same
     * effective-audience rule as the outbox, not the raw Create row count.
     * Several Update rows of a post count once; a status and a resource are
     * counted by their own id; a followers-only or deleted post counts not
     * at all.
     */
    private function countLocalPosts(): int
    {
        $rows = $this->modx->getIterator(Activity::class, [
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE,
            ],
        ]);
        $posts = [];
        foreach ((new Audience($this->modx))->visiblePosts($rows, Audience::VISIBLE) as $post) {
            $status = (int)$post['row']->get('status');
            $resource = (int)$post['row']->get('resource');
            if ($status > 0) {
                $posts['s' . $status] = true;
            } elseif ($resource > 0) {
                $posts['r' . $resource] = true;
            }
        }
        return count($posts);
    }

    /** The actor total, excluding soft-deleted actors once the column exists. */
    private function countActors(): int
    {
        return $this->modx->getCount(Actor::class, $this->softDeleteReady() ? ['deletedon' => null] : []);
    }

    /** Is the deletedon column present? A pre-upgrade table keeps the old total. */
    private function softDeleteReady(): bool
    {
        $service = $this->modx->services?->get('activitypub');
        return $service instanceof Service && $service->actorSoftDeleteReady();
    }

    private function countActiveActors(int $since): int
    {
        $c = $this->modx->newQuery(Activity::class);
        $where = [
            'actor:>' => 0,
            'createdon:>' => $since,
        ];
        // a soft-deleted actor still has activity rows; it is not an active user
        $deleted = $this->deletedActorIds();
        if ($deleted !== []) {
            $where['actor:NOT IN'] = $deleted;
        }
        $c->where($where);
        $c->select('COUNT(DISTINCT actor)');
        // xPDOQuery::prepare() returns the prepared statement; the public
        // $stmt property is not part of its contract.
        $stmt = $c->prepare();
        if (!is_object($stmt)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to prepare the active actor count query.');
            return 0;
        }
        if (!$stmt->execute()) {
            $error = method_exists($stmt, 'errorInfo') ? $stmt->errorInfo() : null;
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                'ActivityPub: unable to execute the active actor count query.' . ($error ? ' ' . print_r($error, true) : '')
            );
            return 0;
        }
        return (int) $stmt->fetchColumn();
    }

    /** @var int[]|null the soft-deleted actor ids, read once per request */
    private ?array $deletedActorIds = null;

    /**
     * The ids of the soft-deleted actors, so the active counts can exclude
     * them. A pre-upgrade table has no deletedon column: the read fails
     * silently and the counts keep their old meaning.
     *
     * @return int[]
     */
    private function deletedActorIds(): array
    {
        if ($this->deletedActorIds !== null) {
            return $this->deletedActorIds;
        }
        $this->deletedActorIds = [];
        $rows = $this->modx->getIterator(Actor::class, ['deletedon:IS NOT' => null]);
        if (!is_iterable($rows)) {
            return $this->deletedActorIds;
        }
        foreach ($rows as $actor) {
            $this->deletedActorIds[] = (int) $actor->get('id');
        }
        return $this->deletedActorIds;
    }

}