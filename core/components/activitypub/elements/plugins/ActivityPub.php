<?php
/**
 * ActivityPub
 *
 * OnPageNotFound: maps /.well-known/webfinger, /.well-known/nodeinfo and
 * /.well-known/host-meta into the Slim front controller under the
 * activitypub.base_path mount point, plus /{base_path}/* API requests, so
 * discovery works without any webserver rewrite rules.
 *
 * OnDocFormPrerender: injects the ActivityPub tab into the resource edit
 * form (the mediascanner house pattern) — an audience combo and a hashtags
 * field, driven by the config JSON of the resource's current TV values. The
 * tab only shows for resources that will federate: it bails on a new
 * resource, before the tables exist, for activitypubExclude resources and
 * for resources of a filtered template. The fields submit with the resource
 * form under plain names; the manager JS lives in
 * assets/components/activitypub/js/mgr/widgets/resource/tab.js.
 *
 * OnDocFormSave / OnDocFormDelete / OnDocPublished / OnDocUnPublished: records
 * Create/Update/Delete ap_activity rows attributed through the
 * activitypub.attribution setting, honoring the activitypubExclude TV and
 * the activitypub.templates template filter, then
 * delivers the saved row to follower inboxes. The audience and hashtags the
 * tab posted are persisted to the activitypubAudience/activitypubHashtags
 * TVs and the audience drives the to/cc addressing and the public flag of
 * the Create/Update row (a Delete keeps the minimal public form). Before the
 * package install has
 * created the tables, the writes skip quietly (Service::tablesReady()). The
 * tree Publish/Unpublish processors fire OnDocPublished/OnDocUnPublished
 * instead of OnDocFormSave, and both events can land in one request for the
 * same resource; a per-request marker on the modX instance keeps the first
 * event to handle a resource+state from being repeated by the others.
 * Document saving and deleting must never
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
use MODX\Revolution\modSystemEvent;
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

                // pre-install: the transport resolver has not created the
                // tables yet, so the activity writes skip quietly until the
                // next request after the tables exist
                if (!$service->tablesReady()) {
                    return;
                }

                // per-template filter: publication is gated, a retraction is
                // never, so an already published post of a now filtered
                // template still retracts its Delete when it goes away
                $isLive = $resource->get('published') && !$resource->get('deleted');
                if ($isLive && !$service->templateAllowed((int)$resource->get('template'))) {
                    return;
                }

                $resourceId = (int)$resource->get('id');

                // the tab posts the audience and hashtags with the resource
                // form; the tree events carry no tab, so an unset key keeps
                // the stored values. The audience of THIS save resolves from
                // the post, then the stored TV, then public — the TV keeps a
                // value the tab can fall back on for the next save.
                $audience = null;
                $postedAudience = $_POST['activitypub_audience'] ?? null;
                if (is_string($postedAudience) && in_array($postedAudience, Service::AUDIENCES, true)) {
                    $audience = $postedAudience;
                }
                if ($audience === null) {
                    try {
                        $tvAudience = $resource->getTVValue('activitypubAudience');
                    } catch (\Throwable) {
                        $tvAudience = null;
                    }
                    $audience = in_array((string)$tvAudience, Service::AUDIENCES, true)
                        ? (string)$tvAudience
                        : Service::AUDIENCE_PUBLIC;
                }

                // persist what the tab posted; a missing TV (setTVValue false
                // or throwing) skips the persistence with one warning per
                // request and never breaks the save
                if (array_key_exists('activitypub_audience', $_POST) || array_key_exists('activitypub_hashtags', $_POST)) {
                    $tvSaved = true;
                    try {
                        if (isset($_POST['activitypub_audience']) && is_string($_POST['activitypub_audience'])) {
                            $tvSaved = (bool)$resource->setTVValue('activitypubAudience', $audience) && $tvSaved;
                        }
                        if (isset($_POST['activitypub_hashtags']) && is_string($_POST['activitypub_hashtags'])) {
                            $hashtags = implode(',', ActivityBuilder::parseHashtags($_POST['activitypub_hashtags']));
                            $tvSaved = (bool)$resource->setTVValue('activitypubHashtags', $hashtags) && $tvSaved;
                        }
                    } catch (\Throwable) {
                        $tvSaved = false;
                    }
                    if (!$tvSaved && empty($modx->activitypub_tv_warned)) {
                        $modx->activitypub_tv_warned = true;
                        $modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the audience/hashtags template variables of resource ' . $resourceId . ' could not be saved (they may not exist on this install); the save continues without persisting the tab.');
                    }
                }

                $actor = $service->resolveActor((int)$resource->get('createdby'));
                if (!$actor) {
                    $modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: no actor to attribute resource ' . $resource->get('id') . ', skipping publication.');
                    return;
                }

                $priorCount = (int)$modx->getCount(Activity::class, ['resource' => $resourceId]);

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

                // the row and its delivery are the shared ones of the backfill
                // engine, so a published and a backfilled post are identical;
                // the audience of the tab drives the addressing of a
                // Create/Update, a retraction keeps the minimal public form
                $activity = $action === ActivityBuilder::ACTION_DELETE
                    ? $service->createActivityRow($resourceId, $actor, $action, $type)
                    : $service->createActivityRow($resourceId, $actor, $action, $type, $audience);
                if (!$activity) {
                    return;
                }

                // federation runs only after the row is saved; a slow or failed
                // delivery must never break the document save
                $service->publishActivity($activity, $actor);
            } catch (\Throwable $e) {
                $failed = $scriptProperties['resource'] ?? null;
                $failedId = $failed instanceof modResource ? $failed->get('id') : '?';
                $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to record activity for resource ' . $failedId . ': ' . $e->getMessage());
            }
        };

        $publishActivity($modx, $scriptProperties);
        break;

    case 'OnDocFormPrerender':
        $renderTab = function (modX $modx, array $scriptProperties) {
            try {
                $resource = $scriptProperties['resource'] ?? null;
                if (($scriptProperties['mode'] ?? null) === modSystemEvent::MODE_NEW || !$resource instanceof modResource) {
                    return;
                }

                // TV opt-out, missing TV counts as included — the tab only
                // shows for resources that will federate
                if ($resource->getTVValue('activitypubExclude')) {
                    return;
                }

                $service = $modx->services->get('activitypub');
                if (!$service instanceof Service) {
                    return;
                }

                // pre-install: no tables, no tab
                if (!$service->tablesReady()) {
                    return;
                }

                if (!$service->templateAllowed((int)$resource->get('template'))) {
                    return;
                }

                $modx->controller->addLexiconTopic('activitypub:default');

                $jsUrl = $service->getOption('jsUrl');
                // same cache buster the CMP Base controller uses
                $lit = (int)$modx->getOption('activitypub.lit', null, 0);

                $modx->regClientStartupScript($jsUrl . 'mgr/activitypub.js?lit=' . $lit);
                $modx->regClientStartupScript($jsUrl . 'mgr/widgets/resource/tab.js?lit=' . $lit);

                // the config the tab widget reads: the resource, its current
                // TV values, the connector and the actions the post-activity
                // viewer (the next increment) will call
                $audience = null;
                try {
                    $audience = $resource->getTVValue('activitypubAudience');
                } catch (\Throwable) {
                    $audience = null;
                }
                $hashtags = null;
                try {
                    $hashtags = $resource->getTVValue('activitypubHashtags');
                } catch (\Throwable) {
                    $hashtags = null;
                }
                $modx->regClientStartupHTMLBlock('
                <script type="text/javascript">
                    Ext.onReady(function() {
                        activitypub.config = ' . $modx->toJSON([
                    'resource' => [
                        'id' => (int)$resource->get('id'),
                        'audience' => in_array((string)$audience, Service::AUDIENCES, true) ? (string)$audience : Service::AUDIENCE_PUBLIC,
                        'hashtags' => (string)$hashtags,
                    ],
                    'connectorUrl' => $service->getOption('connectorUrl'),
                    'actions' => [
                        'inbound' => 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList',
                    ],
                ]) . ';
                    });
                </script>
            ');

                // the house tab injection: the fields live in the
                // activitypub-resource-tab widget and submit with the resource
                // form, the FormPanel serializes the whole <form> DOM on save
                $modx->regClientStartupHTMLBlock('<script type="text/javascript">
                Ext.onReady(function() {
                    var tab = Ext.getCmp("modx-resource-tabs");
                    if (tab && activitypub.config && activitypub.config.resource) {
                        tab.add({
                            title: _("activitypub"),
                            cls: "modx-resource-tab",
                            layout: "form",
                            labelAlign: "top",
                            labelSeparator: "",
                            bodyCssClass: "tab-panel-wrapper main-wrapper",
                            autoHeight: true,
                            defaults: {
                                border: false,
                                msgTarget: "under"
                            },
                            items: [{
                                html: "<p>" + _("activitypub.resource.tab_desc") + "</p>",
                                cls: "panel-desc ls-panel-desc"
                            }, {
                                xtype: "activitypub-resource-tab",
                                resource: activitypub.config.resource.id,
                                audience: activitypub.config.resource.audience,
                                hashtags: activitypub.config.resource.hashtags
                            }]
                        })
                    }
                });
            </script>');
            } catch (\Throwable $e) {
                $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to render the ActivityPub tab: ' . $e->getMessage());
            }
        };

        $renderTab($modx, $scriptProperties);
        break;
}
