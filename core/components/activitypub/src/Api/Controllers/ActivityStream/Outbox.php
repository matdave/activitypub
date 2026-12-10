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
        // the page is cast here, not by Type::int: a Misskey-style pager asks
        // ?page=true, which intval reads as 0 (the root), so the literal true
        // promotes to the first page
        $params = $this->getParams($request, $defaultParams, [], []);
        $page = $this->castPage($params['page']);
        $basePath = rtrim($this->modx->config['site_url'], '/');
        $apiPath = $basePath . $this->config->get('base_path_manage', '/activitypub');

        $condition = ['username' => $request->getAttribute('alias')];

        $actor = $this->modx->getObject(\MatDave\ActivityPub\Model\Actor::class, $condition);
        if (!$actor) {
            throw RestfulException::notFound();
        }
        $owner = $apiPath . '/users/' . $actor->get('username');
        $activityBuilder = new ActivityBuilder($this->modx);
        // one fetch of every public activity row of the actor, because a
        // post is retired by its newest row, which no COUNT can express:
        // the table only grows on publish, edit and delete, so a blog keeps
        // it small and the filter runs in PHP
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
        $posts = $this->visiblePosts($this->modx->getIterator(Activity::class, $c));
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
            $activities = array_slice($posts, $limit * ($page - 1), $limit);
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

    /**
     * The Create activities of the currently visible posts, newest first:
     * one per resource whose newest row is not a tombstone. Rows append
     * chronologically, so the id decides what is newest — an edit keeps the
     * post listed by its Create row, a Delete retracts it entirely, and a
     * later Create republishes it once. Update and Delete rows never appear
     * as items, so paging stays consistent with totalItems.
     *
     * @param iterable<Activity> $activities every candidate row, in any order
     * @return Activity[] the representative Create rows, createdon DESC
     */
    private function visiblePosts(iterable $activities): array
    {
        $newest = [];   // resource => [id, action] of the newest row seen
        $creates = [];  // resource => [id, row] of the newest Create row seen
        foreach ($activities as $activity) {
            $resource = (int)$activity->get('resource');
            $id = (int)$activity->get('id');
            $action = (string)$activity->get('action');
            if (!isset($newest[$resource]) || $id > $newest[$resource]['id']) {
                $newest[$resource] = ['id' => $id, 'action' => $action];
            }
            if ($action === ActivityBuilder::ACTION_CREATE &&
                (!isset($creates[$resource]) || $id > $creates[$resource]['id'])
            ) {
                $creates[$resource] = ['id' => $id, 'row' => $activity];
            }
        }
        $posts = [];
        foreach ($newest as $resource => $newestRow) {
            if ($newestRow['action'] === ActivityBuilder::ACTION_DELETE || !isset($creates[$resource])) {
                continue;
            }
            $posts[] = $creates[$resource]['row'];
        }
        usort($posts, fn(Activity $a, Activity $b) =>
            ((int)$b->get('createdon') <=> (int)$a->get('createdon'))
            ?: ((int)$b->get('id') <=> (int)$a->get('id')));
        return $posts;
    }
}
