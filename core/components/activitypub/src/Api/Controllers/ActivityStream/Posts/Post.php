<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MODX\Revolution\modX;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

class Post extends Restful
{
    /**
     * The Accept media types a federated fetcher sends (lowercase); the
     * comparison trims and lowercases each type before matching
     */
    private const JSON_TYPES = ['application/activity+json', 'application/ld+json', 'application/json'];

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
        if (!$this->wantsActivityJson($request)) {
            // Browsers get the site's rendered page. modx->sendRedirect() is
            // a deliberate no-op behind FederationResponse, so the redirect
            // must be the response itself.
            $location = $this->modx->makeUrl($resource->get('id'), $resource->get('context_key'), '', 'full');
            if (empty($location)) {
                // no permalink to hand the browser over to
                throw RestfulException::notFound();
            }
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: redirecting a browser from ' . $owner . '/posts/' . $id . ' to ' . $location);
            return (new Response(302))
                ->withHeader('Location', $location)
                ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
                ->withHeader('Vary', 'Accept');
        }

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
        return $this->respondWithItem($request, $response)->withHeader('Vary', 'Accept');
    }

    /**
     * Does this request negotiate for the ActivityStreams JSON document?
     * PSR-7 lookups instead of the raw headers array: header values are
     * case-insensitive on the wire.
     */
    private function wantsActivityJson(ServerRequestInterface $request): bool
    {
        if (!$request->hasHeader('Accept')) {
            return false;
        }
        foreach ($request->getHeader('Accept') as $accept) {
            foreach (explode(',', $accept) as $type) {
                if (in_array(strtolower(trim($type)), self::JSON_TYPES, true)) {
                    return true;
                }
            }
        }
        return false;
    }
}
