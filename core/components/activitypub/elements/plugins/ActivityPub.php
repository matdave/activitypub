<?php
/**
 * ActivityPub
 *
 * OnPageNotFound: maps /.well-known/webfinger, /.well-known/nodeinfo and
 * /.well-known/host-meta into the Slim front controller under the
 * activitypub.base_path mount point, plus /{base_path}/* API requests, so
 * discovery works without any webserver rewrite rules.
 *
 * OnDocFormSave / OnDocFormDelete / OnDocPublished / OnDocUnPublished: records
 * Create/Update/Delete ap_activity rows attributed through the
 * activitypub.attribution setting, honoring the activitypubExclude TV, then
 * delivers the saved row to follower inboxes. The tree Publish/Unpublish
 * processors fire OnDocPublished/OnDocUnPublished instead of OnDocFormSave, and
 * both events can land in one request for the same resource; a per-request
 * marker on the modX instance keeps the first event to handle a resource+state
 * from being repeated by the others. Document saving and deleting must never
 * fail because of this plugin, so every branch is wrapped and logged.
 *
 * @package activitypub
 *
 * @property \modX $modx
 * @property array $scriptProperties
 */

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

switch ($modx->event->name) {
    case 'OnPageNotFound':
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if ($requestUri === '') {
            return;
        }

        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return;
        }
        $query = parse_url($requestUri, PHP_URL_QUERY);

        // activitypub.base_path drives the API mount point; normalized the same
        // way by config/settings.php and Service::ownerUri()
        $basePathManage = Service::normalizeBasePath(
            $modx->getOption('activitypub.base_path', null, Service::DEFAULT_BASE_PATH)
        );

        $wellKnown = [
            '/.well-known/webfinger' => '/webfinger',
            '/.well-known/nodeinfo' => '/nodeinfo',
            '/.well-known/host-meta' => '/host-meta',
        ];

        $normalizedPath = rtrim($path, '/') ?: '/';

        if (isset($wellKnown[$normalizedPath])) {
            // rewrite into the API base path, preserving the original query string
            $_SERVER['REQUEST_URI'] = $basePathManage . $wellKnown[$normalizedPath]
                . (is_string($query) && $query !== '' ? '?' . $query : '');
        } elseif ($normalizedPath !== $basePathManage && !str_starts_with($normalizedPath, $basePathManage . '/')) {
            // not a discovery or API request, let MODX handle the 404
            return;
        }

        $frontController = $modx->getOption('activitypub.core_path', null,
                $modx->getOption('core_path', null, MODX_CORE_PATH) . 'components/activitypub/'
            ) . 'public/index.php';

        require $frontController;
        exit;

    case 'OnDocFormSave':
    case 'OnDocFormDelete':
    case 'OnDocPublished':
    case 'OnDocUnPublished':
        $publishActivity = function (modX $modx, array $scriptProperties) {
            try {
                $resource = $scriptProperties['resource'] ?? null;
                if (!$resource instanceof modResource) {
                    return;
                }

                // TV opt-out, missing TV counts as included
                if ($resource->getTVValue('activitypubExclude')) {
                    return;
                }

                $service = $modx->services->get('activitypub');
                if (!$service instanceof Service) {
                    return;
                }

                $attribution = $service->getAttribution();
                $author = null;
                if ($attribution !== Service::ATTRIBUTION_SITE) {
                    // ownership follows the resource creator, not the last editor
                    $author = $modx->getObject(modUser::class, ['id' => (int)$resource->get('createdby')]);
                }
                $actor = match ($attribution) {
                    Service::ATTRIBUTION_SITE => $service->ensureSiteActor(),
                    Service::ATTRIBUTION_AUTHOR => $author ? $service->ensureUserActor($author) : null,
                    Service::ATTRIBUTION_AUTHOR_WITH_FALLBACK
                        => ($author ? $service->ensureUserActor($author) : null) ?? $service->ensureSiteActor(),
                    default => null,
                };
                if (!$actor) {
                    $modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: no actor to attribute resource ' . $resource->get('id') . ', skipping publication.');
                    return;
                }

                $resourceId = (int)$resource->get('id');
                $priorCount = (int)$modx->getCount(Activity::class, ['resource' => $resourceId]);
                $isLive = $resource->get('published') && !$resource->get('deleted');

                if ($isLive && $priorCount === 0) {
                    $action = ActivityBuilder::ACTION_CREATE;
                    $type = ActivityBuilder::OBJECT_TYPE;
                } elseif ($isLive) {
                    $action = ActivityBuilder::ACTION_UPDATE;
                    $type = ActivityBuilder::OBJECT_TYPE;
                } elseif ($priorCount > 0) {
                    // retract what was published; prior rows stay in the outbox history
                    $action = ActivityBuilder::ACTION_DELETE;
                    $type = ActivityBuilder::TOMBSTONE_TYPE;
                } else {
                    // never published and not live: nothing to announce or retract
                    return;
                }

                // per-request dedupe: a manager form save (OnDocFormSave) and a
                // tree publish/unpublish/delete (OnDocPublished/OnDocUnPublished/
                // OnDocFormDelete) can land in one request for the same resource
                // and state. The first event to handle a resource+state wins and
                // records the row; a repeat of the SAME event (sequential form
                // saves) still records its own rows. The marker lives on the
                // modX instance, so it never leaks across requests.
                $handled = $modx->activitypub_handled[$resourceId . ':' . (int)$isLive] ?? null;
                if ($handled !== null && $handled !== $modx->event->name) {
                    return;
                }
                $modx->activitypub_handled[$resourceId . ':' . (int)$isLive] = $modx->event->name;

                // activitypub.base_path, normalized the same way as the
                // OnPageNotFound branch and config/settings.php
                $basePathManage = Service::normalizeBasePath(
                    $modx->getOption('activitypub.base_path', null, Service::DEFAULT_BASE_PATH)
                );
                $owner = rtrim($modx->config['site_url'] ?? '', '/') . $basePathManage
                    . '/users/' . $actor->get('username');

                $activity = $modx->newObject(Activity::class);
                $activity->set('action', $action);
                $activity->set('type', $type);
                $activity->set('resource', $resourceId);
                $activity->set('actor', $actor->get('id'));
                $activity->set('sensitive', 0);
                $activity->set('public', 1);
                $activity->set('createdon', time());
                $activity->set('to', json_encode([ActivityBuilder::PUBLIC_AUDIENCE]));
                $activity->set('cc', json_encode([$owner . '/followers']));
                if (!$activity->save()) {
                    $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: failed to save the ' . $action . ' activity for resource ' . $resourceId . '.');
                    return;
                }

                // federation runs only after the row is saved; a slow or failed
                // delivery must never break the document save
                try {
                    $service->deliverActivity($activity, $actor);
                } catch (\Throwable $e) {
                    $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to deliver the ' . $action . ' activity for resource ' . $resourceId . ': ' . $e->getMessage());
                }
            } catch (\Throwable $e) {
                $failed = $scriptProperties['resource'] ?? null;
                $failedId = $failed instanceof modResource ? $failed->get('id') : '?';
                $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to record activity for resource ' . $failedId . ': ' . $e->getMessage());
            }
        };

        $publishActivity($modx, $scriptProperties);
        break;
}
