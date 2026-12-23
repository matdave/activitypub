<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\Blocklist;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\InboundModeration;
use MatDave\ActivityPub\Utils\Notifications;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MatDave\ActivityPub\Utils\TargetResolver;
use MODX\Revolution\modX;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Inbox extends Restful
{

    /** @var \Psr\Http\Client\ClientInterface */
    protected $client;
    /** @var RequestFactoryInterface  */
    protected $requestFactory;
    /** Activity types with a side effect, answered with 202 when handled */
    private const SIDE_EFFECT_TYPES = ['Follow', 'Undo', 'Create', 'Like', 'Announce', 'Delete'];
    private ?Delivery $delivery = null;
    private ?TargetResolver $resolver = null;
    private ?Blocklist $blocklist = null;
    private ?Notifications $notifications = null;
    public function __construct(
        modX $modx,
        \DI\FactoryInterface $factoryInterface,
        Configuration $config,
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
    )
    {
        $this->client = $client;
        $this->requestFactory = $requestFactory;
        return parent::__construct($modx, $factoryInterface, $config);
    }

    /**
     * Accept a delivered activity. Every POST must carry a verifiable HTTP
     * signature made with a key owned by the activity's actor; unverified,
     * unverifiable or spoofed deliveries are rejected with 401/403.
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     * @throws RestfulException
     */
    public function post(ServerRequestInterface $request): ResponseInterface
    {
        $data = $request->getParsedBody();
        if (!is_array($data)) {
            $data = [];
        }
        $type = $data['type'] ?? null;
        $actor = $data['actor'] ?? null;
        $object = $data['object'] ?? null;
        if (empty($object)) {
            $params = $this->getParams($request);
            if (!empty($params['alias'])) {
                $object = $params['alias'];
            } else {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: inbox request carries no object and the route has no alias (possibly an unreadable body), rejecting.');
                throw RestfulException::badRequest(['error' => 'Object not found']);
            }
        }

        // a blocked host never reaches the signature machinery
        $activityActorUri = $this->normalizeUri($actor);
        if ($activityActorUri !== null && $this->getBlocklist()->isBlocked($activityActorUri)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: inbox refusing an activity from blocked actor ' . $activityActorUri . '.');
            return $this->errorResponse($request, RestfulException::forbidden(['error' => 'Blocked', 'success' => false]));
        }

        $verifier = new MessageVerifier($this->modx);
        $keyId = $verifier->getKeyId($request);
        if ($keyId === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: inbox rejecting a request without a usable Signature header (no keyId), actor: ' . ($activityActorUri ?? 'unknown') . '.');
            return $this->errorResponse($request, RestfulException::unauthorized(['error' => 'Signature missing', 'success' => false]));
        }
        // the fetch of the remote key goes out signed with a local actor's
        // key — secure-mode remotes refuse unsigned fetches
        $credentials = $this->getDelivery()->signingCredentials($this->signingActor($request));
        $key = $verifier->fetchKey($this->requestFactory, $this->client, $keyId, $credentials);
        if ($key === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: inbox rejecting a request whose public key could not be fetched (cause in the preceding fetch error), keyId: ' . $keyId . ', actor: ' . ($activityActorUri ?? 'unknown') . '.');
            return $this->errorResponse($request, RestfulException::unauthorized(['error' => 'Public key not found', 'success' => false]));
        }
        if (!$verifier->verify($request, $key['pem'])) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: inbox rejecting a request that failed signature verification (date, digest or signature), keyId: ' . $keyId . ', actor: ' . ($activityActorUri ?? 'unknown') . '.');
            return $this->errorResponse($request, RestfulException::unauthorized(['error' => 'Signature verification failed', 'success' => false]));
        }
        // the signing key must belong to the acting actor, not just to anyone
        // with a key: fetchKey() only returns an owner vouched for by its own
        // origin, and an activity without an actor or a key without an owner
        // proves nothing about who sent it
        $activityActor = $this->normalizeUri($actor);
        if ($activityActor === null || $key['owner'] === null || $key['owner'] !== $activityActor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: request signed with the key of {$key['owner']} but claims actor {$activityActor}, rejecting.");
            return $this->errorResponse($request, RestfulException::forbidden(['error' => 'Actor does not own the signing key', 'success' => false]));
        }

        $handled = false;
        switch ($type) {
            case 'Follow':
                $handled = $this->handleFollow($request, $actor, $object);
                break;
            case 'Undo':
                $handled = $this->handleUndo($actor, $object);
                break;
            case 'Create':
            case 'Like':
            case 'Announce':
                $handled = $this->storeInbound($type, $data, $object, $this->payloadOf($request));
                break;
            case 'Delete':
                $handled = $this->handleDelete($actor, $object);
                break;
            default:
                $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: inbox received an unhandled activity type ' . (is_string($type) ? $type : 'unknown') . ', ignoring.');
        }

        if ($handled && is_string($type) && in_array($type, self::SIDE_EFFECT_TYPES, true)) {
            return $this->respondWithItem($request, ['success' => true])->withStatus(202);
        }
        return $this->respondWithItem($request, ['success' => $handled]);
    }

    /**
     * The stored inbound activities: an actor's inbox lists the activities
     * that landed on the actor's own posts plus those addressed to the actor
     * itself, the shared inbox lists everything. Newest first.
     *
     * Only rows whose target resolves to a local post an anonymous fetcher
     * may see are listed (ActivityPub §5.6: a shared inbox must not present
     * objects not addressed to Public). The resource column is the target
     * mapping: it holds the local resource id resolved at ingest, while
     * target can name a local post, an actor or an external object alike.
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

        $actor = null;
        $owner = $apiPath;
        if ($request->getAttribute('alias')) {
            $actor = $this->actorForAlias($request);
            if (($redirect = $this->canonicalActorRedirect($request, $actor)) !== null) {
                return $redirect;
            }
            $owner = $apiPath . '/users/' . $actor->get('username');
        }

        $access = $this->access();
        $decision = $access->authorizeInbox($request, $actor);
        if ($decision !== AccessControl::ALLOW) {
            throw $access->exception($decision);
        }

        $moderation = new InboundModeration($this->modx);
        if (!$moderation->isReady()) {
            throw new RestfulException(503, 'Service Unavailable', 'Inbound moderation schema unavailable');
        }
        $c = $this->modx->newQuery(Inbound::class);
        if ($actor) {
            // SQL narrows a personal inbox to the actor's own posts, the rows
            // addressed to the actor and the rows not linked to a post at
            // ingest (a reply to a reply, resolved below); the moderation
            // pass then decides ownership and visibility of each row
            $resourceIds = $this->ownedIds($actor, 'resource');
            $statusIds = $this->ownedIds($actor, 'status');
            $owned = [];
            if ($resourceIds !== []) {
                $owned['resource:IN'] = $resourceIds;
            }
            if ($statusIds !== []) {
                $owned[$resourceIds === [] ? 'status:IN' : 'OR:status:IN'] = $statusIds;
            }
            if ($owned === []) {
                $c->where(['target' => $owner]);
            } else {
                $c->where([$owned]);
                $c->orCondition(['target' => $owner]);
            }
            $c->orCondition([
                ['resource' => null, 'OR:resource:=' => 0],
                ['status' => null, 'OR:status:=' => 0],
            ]);
        }

        // the audience of a target is per post, so the SQL count cannot
        // express it: fetch the candidate rows and filter in PHP
        $audience = new Audience($this->modx);
        $rows = [];
        foreach ($this->modx->getIterator(Inbound::class, $c) as $inbound) {
            $target = $moderation->target($inbound);
            if ($target !== null
                && $moderation->visible($inbound, $actor ? (int)$actor->get('id') : null)
                && $audience->isPublicTarget($target['resource'], $target['status'])) {
                $rows[] = $inbound;
            }
        }
        usort($rows, fn(Inbound $a, Inbound $b) =>
            ((int)$b->get('createdon') <=> (int)$a->get('createdon'))
            ?: ((int)$b->get('id') <=> (int)$a->get('id')));
        $total = count($rows);

        if ($params['page'] > 0) {
            $limit = 10;
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $owner . "/inbox?page=" . $params['page'],
                "type" => "OrderedCollectionPage",
                "totalItems" => $total,
                "partOf" => $owner . "/inbox",
            ];
            if ($total > ($limit * $params['page'])) {
                $response['next'] = $owner . "/inbox?page=" . ($params['page'] + 1);
            }
            if ($params['page'] > 1) {
                $response['prev'] = $owner . "/inbox?page=" . ($params['page'] - 1);
            }
            $response['orderedItems'] = [];
            foreach (array_slice($rows, $limit * ($params['page'] - 1), $limit) as $inbound) {
                $response['orderedItems'][] = $this->inboundItem($inbound);
            }
        } else {
            $response = [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id" => $owner . "/inbox",
                "type" => "OrderedCollection",
                "totalItems" => $total,
                "first" => $owner . "/inbox?page=1"
            ];
        }
        // the listing depends on the target audience and, in secure mode,
        // on the requester: never let a shared cache store it
        return $access->privateResponse($this->respondWithItem($request, $response));
    }

    /**
     * Store a Create/Like/Announce with its resolved local target. A
     * redelivery of the same activity (same remoteid, or same
     * actor+type+target when no remoteid) is skipped silently.
     *
     * @param string|array $object the activity object
     */
    private function storeInbound(string $type, array $activity, $object, string $payload): bool
    {
        $moderation = new InboundModeration($this->modx);
        if (!$moderation->isReady()) {
            throw new RestfulException(503, 'Service Unavailable', 'Inbound moderation schema unavailable');
        }
        $actorUri = $this->normalizeUri($activity['actor'] ?? null);
        if ($actorUri === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: {$type} activity without a usable actor, ignoring.");
            return false;
        }
        $remoteId = $this->normalizeUri($activity['id'] ?? null);
        [$target, $resourceId, $statusId] = $this->inboundTarget($type, $object);

        if ($this->findInbound($actorUri, $remoteId, $type, $target) !== null) {
            return true;
        }

        $inbound = $this->modx->newObject(Inbound::class);
        $inbound->set('actor', $actorUri);
        $inbound->set('type', $type);
        $inbound->set('remoteid', $remoteId);
        $inbound->set('target', $target);
        $inbound->set('resource', $resourceId);
        $inbound->set('status', $statusId);
        $inbound->set('approved', $moderation->requiresApproval($type) ? 0 : 1);
        $inbound->set('payload', $payload);
        $inbound->set('createdon', time());
        if (!$inbound->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: failed to store the inbound {$type} from {$actorUri}.");
            return false;
        }
        $this->recordInboundNotification($type, $inbound, $actorUri);
        return true;
    }

    /**
     * Record the review-box notification of a freshly stored inbound row.
     * Only a resolved local post owned by a local actor is notified; an
     * external target or an unresolved owner writes nothing.
     */
    private function recordInboundNotification(string $inboundType, Inbound $inbound, string $source): void
    {
        $notifType = Notifications::typeForInbound($inboundType);
        if ($notifType === null) {
            return;
        }
        $resource = $inbound->get('resource');
        $status = $inbound->get('status');
        $owner = $this->notificationOwner(
            $resource === null ? 0 : (int)$resource,
            $status === null ? 0 : (int)$status
        );
        if ($owner === null) {
            return;
        }
        $target = $inbound->get('target');
        $this->getNotifications()->record(
            (int)$owner->get('id'),
            $notifType,
            $source,
            is_string($target) ? $target : '',
            (int)$inbound->get('id')
        );
    }

    /**
     * The local actor that owns the resolved post: the status row's actor for
     * a status, the actor of the earliest Create row for a resource. Null
     * when the owner is not a local actor row.
     */
    private function notificationOwner(int $resourceId, int $statusId): ?Actor
    {
        if ($statusId > 0) {
            $status = $this->modx->getObject(Status::class, ['id' => $statusId]);
            if (!$status instanceof Status) {
                return null;
            }
            $actorId = (int)$status->get('actor');
            $actor = $actorId > 0 ? $this->modx->getObject(Actor::class, ['id' => $actorId]) : null;
            return $actor instanceof Actor ? $actor : null;
        }
        if ($resourceId <= 0) {
            return null;
        }
        $canonical = null;
        try {
            foreach ($this->modx->getIterator(Activity::class, [
                'resource' => $resourceId,
                'action' => ActivityBuilder::ACTION_CREATE,
            ]) as $row) {
                if (!$row instanceof Activity) {
                    continue;
                }
                if ($canonical === null) {
                    $canonical = $row;
                    continue;
                }
                $created = (int)$row->get('createdon');
                $bestCreated = (int)$canonical->get('createdon');
                if ($created < $bestCreated
                    || ($created === $bestCreated && (int)$row->get('id') < (int)$canonical->get('id'))) {
                    $canonical = $row;
                }
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to resolve the owner of resource ' . $resourceId . ': ' . $e->getMessage());
            return null;
        }
        if ($canonical === null) {
            return null;
        }
        $actorId = (int)$canonical->get('actor');
        $actor = $actorId > 0 ? $this->modx->getObject(Actor::class, ['id' => $actorId]) : null;
        return $actor instanceof Actor ? $actor : null;
    }

    /**
     * The URI an activity targets and the local post it resolves to (a
     * resource or a status). Like/Announce target their object; a Create
     * targets the object it creates (falling back to the parent it replies
     * to) and its post is the local target the reply answers, when any.
     *
     * @return array{0:?string,1:?int,2:?int} target URI, resolved resource id, resolved status id
     */
    private function inboundTarget(string $type, $object): array
    {
        $objectId = $this->normalizeUri($object);
        $inReplyTo = is_array($object) ? $this->normalizeUri($object['inReplyTo'] ?? null) : null;
        if ($type === 'Create') {
            [$target] = $this->resolveTarget($objectId ?? $inReplyTo);
            [, $resource, $status] = $this->resolveTarget($inReplyTo);
            if ($resource === null && $status === null) {
                [, $resource, $status] = $this->resolveTarget($objectId);
            }
            return [$target, $resource, $status];
        }
        return $this->resolveTarget($objectId);
    }

    /**
     * The local post an inbound URI points at: its canonical URI and the
     * resource or status it belongs to. An URI that points at something else
     * is kept as it is.
     *
     * @return array{0:?string,1:?int,2:?int} canonical target URI, local resource id, local status id
     */
    private function resolveTarget(?string $uri): array
    {
        if ($uri === null) {
            return [null, null, null];
        }
        $resolved = $this->getResolver()->resolve($uri);
        if ($resolved === null) {
            return [$uri, null, null];
        }
        return [
            $resolved['uri'],
            ((int)$resolved['activity']->get('resource')) ?: null,
            ((int)$resolved['activity']->get('status')) ?: null,
        ];
    }

    /**
     * The canonical URI of the local post an inbound URI points at, or the
     * URI itself when it points at something else. A remote that interacted
     * with an alias of the post (its activity URI, the MODX permalink) must
     * not open a second target for the same post.
     */
    private function canonicalTarget(?string $uri): ?string
    {
        if ($uri === null) {
            return null;
        }
        return $this->getResolver()->canonicalUri($uri) ?? $uri;
    }

    /**
     * A previously stored copy of this activity, if any: matched by its
     * remote id when the sender provided one, else by actor+type+target.
     */
    private function findInbound(string $actorUri, ?string $remoteId, string $type, ?string $target): ?Inbound
    {
        if ($remoteId !== null) {
            $existing = $this->modx->getObject(Inbound::class, ['actor' => $actorUri, 'remoteid' => $remoteId]);
            if ($existing !== null) {
                return $existing;
            }
        }
        if ($target !== null) {
            return $this->modx->getObject(Inbound::class, ['actor' => $actorUri, 'type' => $type, 'target' => $target]);
        }
        return null;
    }

    /**
     * Remove the stored Like/Announce an Undo retracts. The original is
     * matched by its remote id when the undo carries one, else by
     * actor+type+target. False means nothing matched, which reads as an
     * unhandled undo.
     *
     * @param string|null $type the undone type when the undo embeds its object, else null
     * @param string|array $object the undo object
     */
    private function removeInboundLikeOrAnnounce(string $actorUri, ?string $type, $object): bool
    {
        $types = $type !== null ? [$type] : ['Like', 'Announce'];
        if (is_array($object)) {
            $byRemoteId = $this->normalizeUri($object['id'] ?? null);
            $byTarget = $this->normalizeUri($object['object'] ?? null);
        } else {
            // the undo object URI is either the original activity id or its target
            $byRemoteId = is_string($object) && $object !== '' ? $object : null;
            $byTarget = $byRemoteId;
        }
        // the stored target is the canonical URI of the post
        $byTarget = $this->canonicalTarget($byTarget);

        $row = null;
        if ($byRemoteId !== null) {
            $row = $this->modx->getObject(Inbound::class, ['actor' => $actorUri, 'remoteid' => $byRemoteId]);
        }
        if ($row === null && $byTarget !== null) {
            foreach ($types as $candidateType) {
                $row = $this->modx->getObject(Inbound::class, ['actor' => $actorUri, 'type' => $candidateType, 'target' => $byTarget]);
                if ($row !== null) {
                    break;
                }
            }
        }
        if ($row === null) {
            return false;
        }
        $inboundId = (int)$row->get('id');
        $row->remove();
        $this->getNotifications()->deleteByInbound($inboundId);
        return true;
    }

    /**
     * Store the follower and reply with a signed Accept, unless the local
     * actor approves followers manually: then the row is stored pending
     * (approved = 0), nothing is delivered yet and the Accept goes out when
     * the manager approves the row in the grid. Runs only after post()
     * verified the request signature.
     *
     * @param string|array $actor the Follow actor, a URI string or object with id
     * @param string|array $object the Follow object, the local actor URI or an embedded object
     */
    private function handleFollow(ServerRequestInterface $request, $actor, $object): bool
    {
        $followerUri = $this->normalizeUri($actor);
        if ($followerUri === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: follow activity without a usable actor, ignoring.');
            return false;
        }

        $username = $request->getAttribute('alias');
        if (empty($username)) {
            $username = $this->localUsernameFromUri($this->normalizeUri($object));
        }
        if (empty($username)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "Follow activity does not reference a local actor: " . ($this->normalizeUri($object) ?? ''));
            return false;
        }
        $nodeActor = $this->getActorDirectory()->forUsername($username);
        if (!$nodeActor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "Follow activity for unknown local actor: " . $username);
            return false;
        }
        // a soft-deleted actor accepts no new follows (no row, no Accept);
        // it keeps serving its Person document until the purge
        if ($nodeActor->isDeleted()) {
            $this->modx->log(modX::LOG_LEVEL_INFO, "Follow activity for the soft-deleted local actor {$username}, ignoring.");
            return false;
        }

        $remote = $this->getDelivery()->fetchActor($followerUri, $nodeActor);
        if ($remote === null) {
            return false;
        }
        // cheap anti-spoof: the document at the claimed URI must claim the same id
        if ($this->normalizeUri($remote['id'] ?? null) !== $followerUri) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: follow actor ' . $followerUri . ' does not match the fetched remote actor document, ignoring.');
            return false;
        }

        // read once: the approved column below and the Accept gate must agree
        $manualApproval = (bool)$nodeActor->get('manuallyApprovesFollowers');
        $follower = $this->modx->getObject(Follower::class, ['actor' => $nodeActor->get('id'), 'user' => $followerUri]);
        if (!$follower) {
            $follower = $this->modx->newObject(Follower::class);
            $follower->set('actor', $nodeActor->get('id'));
            $follower->set('user', $followerUri);
            $follower->set('approved', (int)!$manualApproval);
            $follower->set('createdon', time());
            if (!$follower->save()) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to store the follow of ' . $followerUri . ' on ' . $username . '.');
                return false;
            }
            $this->getNotifications()->record((int)$nodeActor->get('id'), 'follow', $followerUri, '', null);
        }

        // with manual approval the Accept is deferred: it goes out when the
        // manager approves the row (Follower\UpdateFromGrid, on the 0 -> 1
        // transition), not as a reaction to the Follow itself
        if ($manualApproval) {
            return true;
        }

        $owner = $this->ownerUri($nodeActor);
        $accept = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => $owner . '#accepts/followers/' . md5($followerUri),
            'type' => 'Accept',
            'actor' => $owner,
            'object' => [
                'type' => 'Follow',
                'actor' => $followerUri,
                'object' => $owner,
            ],
            'to' => [$followerUri],
        ];
        $inbox = $remote['inbox'] ?? null;
        if (!is_string($inbox) || $inbox === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: remote actor ' . $followerUri . ' exposes no inbox, Accept not sent.');
            return true;
        }
        try {
            $result = $this->getDelivery()->deliverToInbox($inbox, $accept, $nodeActor);
            if (empty($result['ok'])) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: Accept for ' . $followerUri . ' was not accepted by ' . $inbox . ': ' . ($result['error'] ?? 'unknown error'));
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to send the Accept to ' . $inbox . ': ' . $e->getMessage());
        }
        return true;
    }

    /**
     * Apply an undo: an undone Follow removes the follower, an undone
     * Like/Announce removes the stored inbound row. Runs only after post()
     * verified the request signature.
     *
     * @param string|array $actor the Undo actor, a URI string or object with id
     * @param string|array|null $object the Undo object, the original Follow/Like/Announce or the local actor URI
     */
    private function handleUndo($actor, $object): bool
    {
        $followerUri = $this->normalizeUri($actor);
        if ($followerUri === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: undo activity without a usable actor, ignoring.');
            return false;
        }

        $follow = null;
        if (is_array($object)) {
            $type = $object['type'] ?? null;
            if ($type === 'Like' || $type === 'Announce') {
                if ($this->removeInboundLikeOrAnnounce($followerUri, $type, $object)) {
                    return true;
                }
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unhandled undo type ' . $type . ' from ' . $followerUri . ', ignoring.');
                return false;
            }
            if ($type !== 'Follow') {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unhandled undo type ' . (is_string($type) ? $type : 'unknown') . ' from ' . $followerUri . ', ignoring.');
                return false;
            }
            // never remove another actor's follow
            $followActor = $this->normalizeUri($object['actor'] ?? null);
            if ($followActor !== null && $followActor !== $followerUri) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: undo actor ' . $followerUri . ' does not match the undone follow actor ' . $followActor . ', ignoring.');
                return false;
            }
            $follow = $object;
        }

        $localUsername = $this->localUsernameFromUri(
            $this->normalizeUri($follow !== null ? ($follow['object'] ?? null) : $object)
        );
        if ($localUsername === null) {
            // a remote object URI can still undo a Like/Announce we stored
            if (!$this->removeInboundLikeOrAnnounce($followerUri, null, $object)) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: undo does not reference a local actor: ' . (is_string($object) ? $object : ''));
                return false;
            }
            return true;
        }
        $nodeActor = $this->getActorDirectory()->forUsername($localUsername);
        if (!$nodeActor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: undo for unknown local actor: ' . $localUsername);
            return false;
        }
        $follower = $this->modx->getObject(Follower::class, ['actor' => $nodeActor->get('id'), 'user' => $followerUri]);
        if (!$follower) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: undo for an unknown follower ' . $followerUri . ', nothing to remove.');
            return true;
        }
        $follower->remove();
        $this->getNotifications()->deleteByFollowSource($followerUri, (int)$nodeActor->get('id'));
        return true;
    }

    /**
     * Apply a delete: a deleted remote actor removes their follower and
     * inbound rows (never the local actor), a retracted remote post removes
     * the stored copies of it. Runs only after post() verified the request
     * signature.
     *
     * @param string|array $actor the Delete actor, a URI string or object with id
     * @param string|array $object the deleted actor or post, a URI string or object with id
     */
    private function handleDelete($actor, $object): bool
    {
        $actorUri = $this->normalizeUri($actor);
        if ($actorUri === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: delete activity without a usable actor, ignoring.');
            return false;
        }
        $objectUri = $this->normalizeUri($object);
        if ($objectUri === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: delete activity without a usable object, ignoring.');
            return false;
        }

        if ($this->looksLikeActor($objectUri) || $this->isKnownRemoteActor($objectUri)) {
            return $this->removeRemoteActor($actorUri, $objectUri);
        }
        return $this->removeRetractedInbound($actorUri, $objectUri);
    }

    /**
     * Remove everything stored for a remote actor that deleted itself. Only
     * the actor's own delete is honored, and the local actor is never touched.
     */
    private function removeRemoteActor(string $actorUri, string $removedUri): bool
    {
        if ($actorUri !== $removedUri) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: actor {$actorUri} cannot delete the account of {$removedUri}, ignoring.");
            return false;
        }
        foreach ($this->modx->getIterator(Follower::class, ['user' => $removedUri]) as $follower) {
            $follower->remove();
        }
        foreach ($this->modx->getIterator(Inbound::class, ['actor' => $removedUri]) as $inbound) {
            $inbound->remove();
        }
        $this->getNotifications()->deleteBySource($removedUri);
        return true;
    }

    /**
     * Remove our stored copies of a retracted remote object. Rows are matched
     * against the deleting actor so a verified sender can only retract what
     * they sent.
     */
    private function removeRetractedInbound(string $actorUri, string $objectUri): bool
    {
        $stale = [];
        foreach (['target' => $objectUri, 'remoteid' => $objectUri] as $column => $value) {
            foreach ($this->modx->getIterator(Inbound::class, ['actor' => $actorUri, $column => $value]) as $inbound) {
                $stale[(string)$inbound->get('id')] ??= $inbound;
            }
        }
        foreach ($stale as $inbound) {
            $inboundId = (int)$inbound->get('id');
            $inbound->remove();
            $this->getNotifications()->deleteByInbound($inboundId);
        }
        return true;
    }

    /**
     * Does a remote URI address an actor rather than a post? Common actor
     * paths end in /users|accounts|profile|author/{name} or /@{name}.
     */
    private function looksLikeActor(string $uri): bool
    {
        $path = parse_url($uri, PHP_URL_PATH) ?? '';
        return (bool)preg_match('~/(?:users|accounts|profile|author)/[^/]+$~', $path)
            || (bool)preg_match('~/@[^/]+$~', $path);
    }

    /**
     * A URI we already store rows for as an actor id.
     */
    private function isKnownRemoteActor(string $uri): bool
    {
        if ($this->modx->getCount(Follower::class, ['user' => $uri]) > 0) {
            return true;
        }
        return $this->modx->getCount(Inbound::class, ['actor' => $uri]) > 0;
    }

    /**
     * The ids of the resources ('resource') or statuses ('status') this
     * actor has activities for.
     *
     * @return int[]
     */
    private function ownedIds(Actor $actor, string $column): array
    {
        $ids = [];
        try {
            foreach ($this->modx->getIterator(Activity::class, ['actor' => $actor->get('id')]) as $activity) {
                $id = (int)$activity->get($column);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to read the activities of actor ' . $actor->get('username') . ': ' . $e->getMessage());
        }
        return array_values($ids);
    }

    /**
     * Compact activity JSON for a stored row: the essentials from the stored
     * payload, falling back to the row columns when the payload is unusable.
     *
     * @return array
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
     * The JSON exactly as it was received, for the payload column.
     */
    private function payloadOf(ServerRequestInterface $request): string
    {
        return trim((string)$request->getBody());
    }

    /**
     * Render an auth failure inline with the factory's body and status,
     * keeping the {success: false} shape the inbox clients expect instead of
     * the error middleware's rendering.
     */
    private function errorResponse(ServerRequestInterface $request, RestfulException $exception): ResponseInterface
    {
        return $this->respond($request, $exception->getBody())
            ->withStatus($exception->getStatusCode())
            ->withHeader('Content-Type', 'application/json;charset=utf-8');
    }

    /**
     * A URI string or an object carrying an id, else null.
     */
    private function normalizeUri(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (is_array($value)) {
            $id = $value['id'] ?? null;
            if (is_string($id) && $id !== '') {
                return $id;
            }
        }
        return null;
    }

    /**
     * The username of a local owner URI, or a bare alias, else null. The
     * owner URI parse is Service::usernameFromOwnerUri() — the strict
     * parser of the one owner-URI formula — so an inbox that receives a
     * Follow accepts exactly the actors the delivery side advertises. A URI
     * without a host is the route's bare alias.
     */
    private function localUsernameFromUri(?string $uri): ?string
    {
        if ($uri === null || $uri === '') {
            return null;
        }
        if (parse_url($uri, PHP_URL_HOST) === false || parse_url($uri, PHP_URL_HOST) === null) {
            // route alias fallback
            return $uri;
        }
        return Service::usernameFromOwnerUri($this->modx, $uri);
    }

    /**
     * The owner URI comes from Service::ownerUriFor() — the one formula of
     * this extra — so the Accept ids and keyIds this inbox builds match the
     * actor URIs the delivery side advertises, whatever
     * activitypub.base_path is set to.
     */
    private function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    /**
     * The local actor whose key signs this inbox's outgoing fetches: the
     * receiving actor of the route when it resolves, else the site actor —
     * a remote in authorized-fetch mode verifies these GETs against the key
     * our actor document advertises.
     */
    private function signingActor(ServerRequestInterface $request): ?Actor
    {
        $username = $request->getAttribute('alias');
        if (is_string($username) && $username !== '') {
            $actor = $this->getActorDirectory()->forUsername($username);
            if ($actor) {
                return $actor;
            }
        }
        $service = $this->modx->services->get('activitypub');
        return $service instanceof Service ? $service->ensureSiteActor() : null;
    }

    private function getResolver(): TargetResolver
    {
        return $this->resolver ??= new TargetResolver($this->modx);
    }

    private function getBlocklist(): Blocklist
    {
        return $this->blocklist ??= new Blocklist($this->modx);
    }

    private function getDelivery(): Delivery
    {
        return $this->delivery ??= new Delivery($this->modx, $this->client);
    }

    private function getNotifications(): Notifications
    {
        return $this->notifications ??= new Notifications($this->modx);
    }
}
