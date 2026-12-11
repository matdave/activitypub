<?php

namespace MatDave\ActivityPub\Api\Controllers\NodeInfo;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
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
        $localPosts = $this->modx->getCount(
            Activity::class,
            ['action:IN' => ['Create']]
        );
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
                    "total" => $this->modx->getCount(Actor::class),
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