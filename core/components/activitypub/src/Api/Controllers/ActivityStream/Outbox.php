<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Outbox extends Restful
{
    /**
     * @throws \DateInvalidTimeZoneException
     * @throws RestfulException
     */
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
        $owner = $apiPath . '/users/' . $actor->get('username');
        $activityBuilder = new ActivityBuilder($this->modx);
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'actor' => $actor->id,
            'public' => true,
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE
            ]
        ]);
        $total = $this->modx->getCount(Activity::class, $c);
        if ($params['page'] > 0) {
            $limit = 10;
            $response = [
                "@context" => [
                    "https://www.w3.org/ns/activitystreams",
                    [
                        "ostatus" => "http://ostatus.org#",
                        "atomUri" => "ostatus:atomUri",
                        "sensitive" => "as:sensitive",
                    ]
                ],
                "id" => $owner . "/outbox?page=" . $params['page'],
                "type" => "OrderedCollectionPage",
                "totalItems" => $total,
                "partOf" => $owner . "/outbox",
            ];
            if ($total > ($limit * $params['page'])) {
                $response['next'] = $owner . "/outbox?page=" . ($params['page'] + 1);
            }
            if ($params['page'] > 1) {
                $response['prev'] = $owner . "/outbox?page=" . ($params['page'] - 1);
            }
            $response['orderedItems'] = [];
            $c->sortby('createdon', 'DESC');
            $c->limit($limit, $limit * ($params['page'] - 1));
            $activities = [];
            foreach ($this->modx->getIterator(Activity::class, $c) as $activity) {
                $activities[] = $activity;
            }
            // one grouped query for the counts of the whole page, one query for
            // the row that published every post of the page, one query for
            // the ap_resource hashtags of the whole page
            $activityBuilder->primeCanonicalIds($activities);
            $activityBuilder->primeCounts($activities, $owner);
            $activityBuilder->primeResourceTags($activities);
            foreach ($activities as $activity) {
                $response['orderedItems'][] = $activityBuilder->buildActivity($activity, $owner);
            }
        } else {
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $owner . "/outbox",
                "type" => "OrderedCollection",
                "totalItems" => $total,
                "first" => $owner . "/outbox?page=1"
            ];
        }

        return $this->respondWithItem($request, $response);
    }
}
