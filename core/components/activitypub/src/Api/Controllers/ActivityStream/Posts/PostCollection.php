<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\TargetResolver;
use MODX\Revolution\modX;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The replies, likes and shares of a local post, listed as the inbound
 * activities that the remote actors sent for it.
 */
abstract class PostCollection extends Restful
{
    /** The name of the collection, the last segment of its URI */
    protected const COLLECTION = '';

    /** The inbound activity type the collection lists */
    protected const TYPE = '';

    /** The number of activities on one page */
    private const LIMIT = 10;

    private ?TargetResolver $resolver = null;

    /**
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

        $actor = $this->modx->getObject(Actor::class, ['username' => $request->getAttribute('alias')]);
        if (!$actor) {
            throw RestfulException::notFound();
        }
        $resolved = $this->getResolver()->resolve(
            ActivityBuilder::postUri($this->ownerUri($actor), (int)$request->getAttribute('id'))
        );
        if ($resolved === null) {
            throw RestfulException::notFound();
        }
        $activity = $resolved['activity'];
        $resource = $resolved['resource'];
        $status = $resolved['status'];
        // only a published post has collections, a tombstone does not
        if (
            !in_array($activity->get('action'), [ActivityBuilder::ACTION_CREATE, ActivityBuilder::ACTION_UPDATE], true) ||
            (empty($resource) && empty($status))
        ) {
            throw RestfulException::notFound();
        }
        if ($resource && (!$resource->get('published') || $resource->get('deleted'))) {
            throw RestfulException::notFound();
        }
        if ($status && (new Audience($this->modx))->statusDeleted(
            (int)$status->get('id'),
            (int)$activity->get('actor')
        )) {
            throw RestfulException::notFound();
        }

        $access = $this->access();
        $decision = $access->authorize($request, $activity, $actor);
        if ($decision !== AccessControl::ALLOW) {
            throw $access->exception($decision);
        }

        $postUri = $resolved['uri'];
        $collectionUri = $postUri . '/' . static::COLLECTION;

        $c = $this->modx->newQuery(Inbound::class);
        $this->filter($c, $postUri, (int)($resource?->get('id') ?? 0), (int)($status?->get('id') ?? 0));
        $total = $this->modx->getCount(Inbound::class, $c);

        if ($params['page'] > 0) {
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $collectionUri . "?page=" . $params['page'],
                "type" => "OrderedCollectionPage",
                "totalItems" => $total,
                "partOf" => $collectionUri,
            ];
            if ($total > (self::LIMIT * $params['page'])) {
                $response['next'] = $collectionUri . "?page=" . ($params['page'] + 1);
            }
            if ($params['page'] > 1) {
                $response['prev'] = $collectionUri . "?page=" . ($params['page'] - 1);
            }
            $response['orderedItems'] = [];
            $c->sortby('createdon', 'DESC');
            $c->limit(self::LIMIT, self::LIMIT * ($params['page'] - 1));
            foreach ($this->modx->getIterator(Inbound::class, $c) as $inbound) {
                $response['orderedItems'][] = $this->inboundItem($inbound);
            }
        } else {
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $collectionUri,
                "type" => "OrderedCollection",
                "totalItems" => $total,
                "first" => $collectionUri . "?page=1"
            ];
        }

        $built = $this->respondWithItem($request, $response);
        return $access->isRestricted($activity) ? $access->privateResponse($built) : $built;
    }

    /**
     * Restrict the query to the activities of this collection.
     *
     * A like and a share name the post they target, and the target id
     * (resource or status) they resolved to names the same post, so a row
     * stored before the targets were normalized is listed as well.
     *
     * @param \xPDO\xPDOQuery $c
     */
    protected function filter($c, string $postUri, int $resourceId, int $statusId = 0): void
    {
        $target = [];
        $hasTarget = false;
        if ($resourceId > 0) {
            $target['resource'] = $resourceId;
            $hasTarget = true;
        }
        if ($statusId > 0) {
            $target[$hasTarget ? 'OR:status' : 'status'] = $statusId;
            $hasTarget = true;
        }
        $target[$hasTarget ? 'OR:target:=' : 'target:='] = $postUri;
        // the nested group keeps the OR inside the parentheses
        $c->where([
            'type' => static::TYPE,
            $target,
        ]);
    }

    /**
     * Compact activity JSON for a stored row, the shape the inbox lists.
     */
    private function inboundItem(Inbound $inbound): array
    {
        $payloadJson = (string)$inbound->get('payload');
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            if ($payloadJson !== '') {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: stored inbound payload ' . ($inbound->get('remoteid') ?: '#' . $inbound->get('id')) . ' does not decode.');
            }
            $payload = [];
        }
        $object = $payload['object'] ?? $inbound->get('target');
        if (is_array($object)) {
            $minimal = [];
            foreach (['id', 'type'] as $key) {
                if (isset($object[$key])) {
                    $minimal[$key] = $object[$key];
                }
            }
            $object = $minimal ?: null;
        }
        return [
            'id' => $payload['id'] ?? $inbound->get('remoteid'),
            'type' => $payload['type'] ?? $inbound->get('type'),
            'actor' => $payload['actor'] ?? $inbound->get('actor'),
            'object' => $object,
        ];
    }

    /**
     * The owner URI comes from Service::ownerUriFor() — the one formula of
     * this extra.
     */
    private function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    private function getResolver(): TargetResolver
    {
        return $this->resolver ??= new TargetResolver($this->modx);
    }
}
