<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\OutboundApproval;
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
        $actor = $this->actorForAlias($request);
        if (($redirect = $this->canonicalActorRedirect($request, $actor)) !== null) {
            return $redirect;
        }
        $owner = $apiPath . '/users/' . $actor->get('username');
        $id = $request->getAttribute('id');
        $activity = $this->modx->getObject(
            \MatDave\ActivityPub\Model\Activity::class,
            ['id' => $id, 'actor' => $actor->id]
        );

        if (empty($activity) || (!$activity->get('resource') && !$activity->get('status'))) {
            throw RestfulException::notFound();
        }
        if (!(new OutboundApproval($this->modx))->servable($activity)) {
            // awaiting outbound approval: the post does not exist yet
            throw $this->access()->exception(AccessControl::DENY_NOT_FOUND);
        }
        $status = null;
        if ($activity->get('status')) {
            $status = $this->modx->getObject(
                \MatDave\ActivityPub\Model\Status::class,
                ['id' => $activity->get('status')]
            );
            if (empty($status)) {
                throw RestfulException::notFound();
            }
        }
        $resource = $activity->get('resource')
            ? $this->modx->getObject(
                \MODX\Revolution\modResource::class,
                ['id' => $activity->get('resource'), 'published' => true, 'deleted'=> false]
            )
            : null;
        if ($activity->get('resource') && empty($resource)) {
            throw RestfulException::notFound();
        }

        $access = $this->access();
        $decision = $access->authorize($request, $activity, $actor);
        if ($decision !== AccessControl::ALLOW) {
            if (!$this->wantsActivityJson($request)) {
                // Browsers cannot sign. A followers-only post answers the same
                // 404 as an unauthorized fetcher instead of redirecting to a
                // page that advertises it. A public post in secure mode keeps
                // the redirect: the HTML page is not protected.
                $decision = $access->isAudienceRestricted($activity)
                    ? AccessControl::DENY_NOT_FOUND
                    : AccessControl::ALLOW;
            }
            if ($decision !== AccessControl::ALLOW) {
                throw $access->exception($decision);
            }
        }

        if (!$this->wantsActivityJson($request) && $resource) {
            // Browsers get the site's rendered page. A status has no HTML
            // page (no url), so it falls through to the JSON document.
            // modx->sendRedirect() is
            // a deliberate no-op behind FederationResponse, so the redirect
            // must be the response itself.
            $location = $this->modx->makeUrl($resource->get('id'), $resource->get('context_key'), '', 'full');
            if (empty($location)) {
                // no permalink to hand the browser over to
                throw RestfulException::notFound();
            }
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: redirecting a browser from ' . $owner . '/posts/' . $id . ' to ' . $location);
            $redirect = (new Response(302))
                ->withHeader('Location', $location)
                ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
                ->withHeader('Vary', 'Accept');
            return $access->isRestricted($activity) ? $access->privateResponse($redirect) : $redirect;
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
        // the object carries moderated reply/like/share counts
        $this->moderatedResponse();
        $built = $this->respondWithItem($request, $response)->withHeader('Vary', 'Accept');
        return $access->isRestricted($activity) ? $access->privateResponse($built) : $built;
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
