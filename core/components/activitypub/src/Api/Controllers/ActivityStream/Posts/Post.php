<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Post extends Restful
{
    /**
     * @throws RestfulException
     */
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $basePath = rtrim($this->modx->config['site_url'], '/');
        $apiPath = $basePath . $this->config->get('base_path_manage', '/activitypub');
        $condition = ['username' => $request->getAttribute('alias')];

        $actor = $this->modx->getObject(\MatDave\ActivityPub\Model\Actor::class, $condition);
        if (!$actor) {
            throw RestfulException::notFound();
        }
        $owner = $apiPath . '/users/' . $actor->get('username');
        $response = [];
        $id = $request->getAttribute('id');
        $activity = $this->modx->getObject(
            \MatDave\ActivityPub\Model\Activity::class,
            ['id' => $id, 'actor' => $actor->id]
        );

        if (empty($activity) || empty($activity->get('resource'))) {
            throw RestfulException::notFound();
        }
        $resource = $this->modx->getObject(
            \MODX\Revolution\modResource::class,
            ['id' => $activity->get('resource'), 'published' => true, 'deleted'=> false]
        );
        if (empty($resource)) {
            throw RestfulException::notFound();
        }
        $headers = $request->getHeaders();
        if (
            !empty($headers['Accept']) &&
            ( in_array('application/activity+json', $headers['Accept']) ||
                in_array('application/ld+json', $headers['Accept'])  ||
                in_array('application/json', $headers['Accept']) )
        ) {
            // one query for the row that published this post, one for its
            // ap_resource hashtags
            $activityBuilder = new ActivityBuilder($this->modx);
            $activityBuilder->primeCanonicalIds([$activity]);
            $activityBuilder->primeResourceTags([$activity]);
            $response = array_merge(
                [
                    "@context" => [
                        "https://www.w3.org/ns/activitystreams"
                    ],
                ],
                $activityBuilder->buildObject($activity, $owner)
            );
        } else {
            $this->modx->sendRedirect($this->modx->makeUrl($resource->get('id'), $resource->get('context'), '', 'full'));
        }
        return $this->respondWithItem($request, $response);
    }
}