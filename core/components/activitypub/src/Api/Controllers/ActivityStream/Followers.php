<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Follower;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Followers extends Restful
{
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $defaultParams = [
            'page' => 0,
        ];
        $paramsCast = [
            'page' => 'int'
        ];
        $params = $this->getParams($request, $defaultParams, $paramsCast, []);
        $basePath = rtrim($this->modx->config['site_url'], '/');
        $apiPath = $basePath . $this->config->get('base_path_manage', '/activitypub');

        $condition = ['username' => $request->getAttribute('alias')];

        $actor = $this->modx->getObject(\MatDave\ActivityPub\Model\Actor::class, $condition);
        if (!$actor) {
            throw RestfulException::notFound();
        }
        $access = $this->access();
        $decision = $access->authorize($request, null, $actor);
        if ($decision !== AccessControl::ALLOW) {
            throw $access->exception($decision);
        }
        $owner = $apiPath . '/users/' . $actor->get('username');
        $c = $this->modx->newQuery(Follower::class);
        $c->where([
            'actor' => $actor->id,
            'approved' => 1
        ]);
        $total = $this->modx->getCount(Follower::class, $c);
        if ($params['page'] > 0) {
            $limit = 10;
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $owner . "/followers",
                "type" => "OrderedCollectionPage",
                "totalItems" => $total,
                "partOf" => $owner . "/followers",
            ];
            if ($total > ($limit * $params['page'])) {
                $response['next'] = $owner . "/followers?page=" . ($params['page'] + 1);
            }
            if ($params['page'] > 1) {
                $response['prev'] = $owner . "/followers?page=" . ($params['page'] - 1);
            }
            $response['orderedItems'] = [];
            $c->sortby('createdon', 'ASC');
            $c->limit($limit, $limit * ($params['page'] - 1));
            $collection = $this->modx->getIterator(Follower::class, $c);
            foreach ($collection as $follower) {
                $response['orderedItems'][] = $follower->get('user');
            }
        } else {
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $owner . "/followers",
                "type" => "OrderedCollection",
                "totalItems" => $total,
                "first" => $owner . "/followers?page=1"
            ];
        }

        $built = $this->respondWithItem($request, $response);
        return $access->requiresSignedRequests() ? $access->privateResponse($built) : $built;
    }
}