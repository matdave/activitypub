<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream;

use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Utils\ActorDocument;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Actor extends Restful
{
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->actorForAlias($request);
        if (($redirect = $this->canonicalActorRedirect($request, $actor)) !== null) {
            return $redirect;
        }

        return $this->respondWithItem($request, (new ActorDocument($this->modx))->build($actor));
    }
}
