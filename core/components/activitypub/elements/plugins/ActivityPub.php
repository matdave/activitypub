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
 * form (the mediascanner house pattern) — an audience combo, a hashtags
 * field and the exclude checkbox, driven by the config JSON of the
 * resource's ap_resource row (before the 0.6.0 upgrade migration has run,
 * by the legacy template variable values). The tab shows for excluded
 * resources too — the checkbox is how exclusion is undone — and only hides
 * for a new resource, before the tables exist or for a resource of a
 * filtered template. The fields submit with the resource form under plain
 * names; the manager JS lives in
 * assets/components/activitypub/js/mgr/widgets/resource/tab.js.
 *
 * OnDocFormSave / OnDocFormDelete / OnDocPublished / OnDocUnPublished: records
 * Create/Update/Delete ap_activity rows attributed through the
 * activitypub.attribution setting, honoring the per-resource opt-out stored
 * in ap_resource (the tab's exclude checkbox) and the activitypub.templates
 * template filter, then delivers the saved row to follower inboxes. The
 * audience, hashtags and exclude state the tab posted are persisted to the
 * resource's ap_resource row and the audience drives the to/cc addressing
 * and the public flag of the Create/Update row (a Delete keeps the minimal
 * public form). A save that changes none of the federated content is
 * suppressed: the content signature of the save (ActivityBuilder::
 * contentSignature()) matches the newest Create/Update row, no row is
 * written and nothing is delivered (the first publish always federates, a
 * Delete is never suppressed). Before the package install has created the
 * tables, the writes skip quietly (Service::tablesReady()). The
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
        // way by config/settings.php and Service::ownerUriFor()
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

                $service = $modx->services->get('activitypub');
                if (!$service instanceof Service) {
                    return;
                }

                $resourceId = (int)$resource->get('id');

                // the per-resource settings live in ap_resource since 0.6.0.
                // The tab posts the audience, hashtags and exclude checkbox
                // with the resource form; the POST is authoritative then.
                // The tree events carry no tab, so the stored row wins, with
                // the pre-0.6.0 template variables migrated one last time
                // when the resource has no row yet.
                $tabPosted = array_key_exists('activitypub_audience', $_POST)
                    || array_key_exists('activitypub_hashtags', $_POST)
                    || array_key_exists('activitypub_exclude', $_POST);
                $postedAudience = null;
                $postedHashtags = null;
                $settings = null;
                if ($tabPosted) {
                    $postedAudience = $_POST['activitypub_audience'] ?? null;
                    $postedHashtags = $_POST['activitypub_hashtags'] ?? null;
                    // the widget carries the checkbox in a hidden input, so
                    // the key is present whether it is checked or not
                    $savedSettings = $service->saveResourceData(
                        $resource,
                        is_string($postedAudience) && in_array($postedAudience, Service::AUDIENCES, true)
                            ? $postedAudience
                            : null,
                        is_string($postedHashtags) ? $postedHashtags : null,
                        array_key_exists('activitypub_exclude', $_POST)
                            ? (bool)$_POST['activitypub_exclude']
                            : null
                    );
                    if ($savedSettings === null) {
                        // pre-install: the ap_resource table is not there yet,
                        // the tab is not persisted, the save continues
                        $settings = null;
                    } else {
                        $settings = $savedSettings['row'];
                    }
                    // the tab the manager posted still drives the addressing
                    // of this save even when the persistence failed
                    if (($savedSettings === null || !$savedSettings['saved']) && empty($modx->activitypub_settings_warned)) {
                        $modx->activitypub_settings_warned = true;
                        $modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the ActivityPub settings of resource ' . $resourceId . ' could not be saved (the ap_resource table may not exist on this install); the save continues without persisting the tab.');
                    }
                } else {
                    $settings = $service->resourceSettings($resource);
                }

                // the opt-out gate: a missing row means not excluded, so a
                // pre-migration state never crashes
                if ($settings !== null && (int)$settings->get('exclude') === 1) {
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

                // the audience of THIS save comes from the ap_resource row;
                // when the row could not be read (pre-install), a valid
                // posted audience still drives this save
                $audience = Service::AUDIENCE_PUBLIC;
                if ($settings !== null && in_array((string)$settings->get('audience'), Service::AUDIENCES, true)) {
                    $audience = (string)$settings->get('audience');
                } elseif ($tabPosted && is_string($postedAudience) && in_array($postedAudience, Service::AUDIENCES, true)) {
                    $audience = $postedAudience;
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

                // the no-op Update suppression: a save that changes none of
                // the federated content (title, rendered content, permalink,
                // audience, hashtags, sensitive) writes no row and delivers
                // nothing. A Create is never suppressed (the first publish
                // always federates) and neither is a Delete. The newest row
                // predating the hash column carries no hash, so the first
                // save after the upgrade federates one Update and stores the
                // hash; from then on the suppression works.
                $builder = new ActivityBuilder($modx);
                $tags = $settings !== null
                    ? ActivityBuilder::decodeTags((string)$settings->get('hashtags'))
                    : [];
                $contentHash = null;
                if ($action !== ActivityBuilder::ACTION_DELETE) {
                    $contentHash = $builder->contentSignature($resource, $audience, $tags);
                    if (
                        $action === ActivityBuilder::ACTION_UPDATE
                        && $service->latestContentHash($resourceId, (int)$actor->get('id')) === $contentHash
                    ) {
                        return;
                    }
                }

                // the row and its delivery are the shared ones of the backfill
                // engine, so a published and a backfilled post are identical;
                // the audience of the tab drives the addressing of a
                // Create/Update, a retraction keeps the minimal public form
                $activity = $action === ActivityBuilder::ACTION_DELETE
                    ? $service->createActivityRow($resourceId, $actor, $action, $type)
                    : $service->createActivityRow($resourceId, $actor, $action, $type, $audience, $contentHash);
                if (!$activity) {
                    return;
                }
                if ($action === ActivityBuilder::ACTION_DELETE) {
                    // the resource is going away, its settings row with it
                    $service->deleteResourceData($resourceId);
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

                // the config the tab widget reads: the resource, its stored
                // ap_resource state (the legacy template variables until the
                // 0.6.0 migration has run), the connector and the actions the
                // post-activity viewer calls. Read only — the tab shows for
                // excluded resources too, the checkbox is how exclusion is
                // undone.
                $audience = Service::AUDIENCE_PUBLIC;
                $hashtags = '';
                $exclude = false;
                $settings = $service->getResourceData((int)$resource->get('id'));
                if ($settings !== null) {
                    $storedAudience = (string)$settings->get('audience');
                    if (in_array($storedAudience, Service::AUDIENCES, true)) {
                        $audience = $storedAudience;
                    }
                    $hashtags = implode(', ', ActivityBuilder::decodeTags((string)$settings->get('hashtags')));
                    $exclude = (int)$settings->get('exclude') === 1;
                } else {
                    try {
                        $storedAudience = (string)$resource->getTVValue(Service::TV_AUDIENCE);
                        if (in_array($storedAudience, Service::AUDIENCES, true)) {
                            $audience = $storedAudience;
                        }
                    } catch (\Throwable) {
                    }
                    try {
                        $exclude = (bool)$resource->getTVValue(Service::TV_EXCLUDE);
                    } catch (\Throwable) {
                    }
                    try {
                        $rawTags = $resource->getTVValue(Service::TV_HASHTAGS);
                        $hashtags = is_string($rawTags) ? $rawTags : '';
                    } catch (\Throwable) {
                    }
                }
                $modx->regClientStartupHTMLBlock('
                <script type="text/javascript">
                    Ext.onReady(function() {
                        activitypub.config = ' . $modx->toJSON([
                    'resource' => [
                        'id' => (int)$resource->get('id'),
                        'audience' => $audience,
                        'hashtags' => $hashtags,
                        'exclude' => $exclude,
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
                                hashtags: activitypub.config.resource.hashtags,
                                exclude: activitypub.config.resource.exclude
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
