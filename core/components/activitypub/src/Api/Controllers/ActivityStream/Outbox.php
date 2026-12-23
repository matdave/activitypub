<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream;

use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\OutboundApproval;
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
        // the page is cast here, not by Type::int: a Misskey-style pager asks
        // ?page=true, which intval reads as 0 (the root), so the literal true
        // promotes to the first page
        $params = $this->getParams($request, $defaultParams, [], []);
        $page = $this->castPage($params['page']);
        $basePath = rtrim($this->modx->config['site_url'], '/');
        $apiPath = $basePath . $this->config->get('base_path_manage', '/activitypub');

        $actor = $this->actorForAlias($request);
        if (($redirect = $this->canonicalActorRedirect($request, $actor)) !== null) {
            return $redirect;
        }
        $owner = $apiPath . '/users/' . $actor->get('username');
        $access = $this->access();
        $decision = $access->authorize($request, null, $actor);
        if ($decision !== AccessControl::ALLOW) {
            throw $access->exception($decision);
        }
        $activityBuilder = new ActivityBuilder($this->modx);
        // one fetch of every activity row of the actor: a post is retired
        // by its newest row, which no COUNT can express, and the audience
        // of a post is the audience of that newest row. The table only
        // grows on publish, edit and delete, so a blog keeps it small and
        // the filter runs in PHP
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'actor' => $actor->id,
            'action:IN' => [
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::ACTION_UPDATE,
                ActivityBuilder::ACTION_DELETE
            ]
        ]);
        $rows = $this->modx->getIterator(Activity::class, $c);
        $approval = new OutboundApproval($this->modx);
        if ($approval->enabled()) {
            // a pending row is invisible until approved, and a post with no
            // approved snapshot is not listed at all
            $rows = array_filter(iterator_to_array($rows, false), static fn(Activity $row): bool => !OutboundApproval::gated($row) || OutboundApproval::isApproved($row));
        }
        $posts = (new Audience($this->modx))->visiblePosts($rows);
        if ($approval->enabled()) {
            $posts = array_values(array_filter($posts, static fn(array $post): bool => $approval->newestApproved($post['row']) !== null));
        }
        if (!$access->canSeeRestricted($request, $actor)) {
            $posts = array_values(array_filter(
                $posts,
                fn(array $post) => $post['audience'] !== Service::AUDIENCE_FOLLOWERS,
            ));
        }
        $total = count($posts);
        if ($page > 0) {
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
                "id" => $owner . "/outbox?page=" . $page,
                "type" => "OrderedCollectionPage",
                "totalItems" => $total,
                "partOf" => $owner . "/outbox",
            ];
            if ($total > ($limit * $page)) {
                $response['next'] = $owner . "/outbox?page=" . ($page + 1);
            }
            if ($page > 1) {
                $response['prev'] = $owner . "/outbox?page=" . ($page - 1);
            }
            $response['orderedItems'] = [];
            // one grouped query for the counts of the whole page, one query for
            // the row that published every post of the page, one query for
            // the ap_resource hashtags of the whole page
            $activities = array_slice(array_column($posts, 'row'), $limit * ($page - 1), $limit);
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

        // moderated content (mutes, term filters, held interactions and
        // posts awaiting approval) can change at any moment: a shared cache
        // must revalidate instead of serving a stale copy for an hour
        $this->moderatedResponse();
        $built = $this->respondWithItem($request, $response);
        return $access->requiresSignedRequests() ? $access->privateResponse($built) : $built;
    }

    /**
     * The page number of the raw page parameter: the literal true is the
     * first page (the Misskey pager form), every other value casts exactly
     * as Type::int cast it before.
     */
    private function castPage(mixed $value): int
    {
        if (is_string($value) && strtolower(trim($value)) === 'true') {
            return 1;
        }
        return intval($value);
    }

}
