<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\OutboundApproval;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Activity extends Restful
{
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
        $activity = $this->modx->getObject(\MatDave\ActivityPub\Model\Activity::class, ['id' => $id, 'actor' => $actor->id]);

        if (empty($activity) || (!$activity->get('resource') && !$activity->get('status'))) {
            throw RestfulException::notFound();
        }
        if (!(new OutboundApproval($this->modx))->servable($activity)) {
            throw $this->access()->exception(AccessControl::DENY_NOT_FOUND);
        }
        if ($activity->get('status')) {
            $status = $this->modx->getObject(
                \MatDave\ActivityPub\Model\Status::class,
                ['id' => $activity->get('status')]
            );
            if (empty($status)) {
                throw RestfulException::notFound();
            }
        }

        $access = $this->access();
        $decision = $access->authorize($request, $activity, $actor);
        if ($decision !== AccessControl::ALLOW) {
            throw $access->exception($decision);
        }

        // one query for the row that published this post, one for its
        // ap_resource hashtags
        $activityBuilder = new ActivityBuilder($this->modx);
        $activityBuilder->primeCanonicalIds([$activity]);
        $activityBuilder->primeResourceTags([$activity]);
        $response = $activityBuilder->buildActivity($activity, $owner);

        // the object carries moderated reply/like/share counts
        $this->moderatedResponse();
        $built = $this->respondWithItem($request, $response);
        return $access->isRestricted($activity) ? $access->privateResponse($built) : $built;
    }
}
