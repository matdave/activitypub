<?php

/**
 * Upgrade migration (0.6.0): carries the per-resource ActivityPub state of
 * the pre-0.6.0 template variables (activitypubExclude, activitypubAudience,
 * activitypubHashtags) into ap_resource rows — the TV values are
 * authoritative for this one-time pass — and then removes the three template
 * variable elements, their template joins and their stored values.
 *
 * It runs as a scriptsBefore vehicle on every install and upgrade, in both
 * the transport and the GPM context: before the transport tables vehicle
 * creates ap_resource (the script creates it itself when missing) and before
 * a GPM update would remove the template variables — whose removal cascades
 * the stored values (the composite TemplateVarResources), so the pass must
 * be ahead of it.
 *
 * Idempotent: a resource that already carries a row is skipped, and the
 * template variables are only removed when nothing non-default is left
 * unmigrated — a failing pass keeps them, so the next upgrade retries and
 * the stored values are never destroyed unread.
 *
 * $action is the package action: 0 install, 1 upgrade, 2 uninstall.
 *
 * No `use` statements: GPM's packing strips them with a dollar-anchored
 * regex PCRE does not match before a `\r`, so a CRLF script would keep them
 * inside the packed wrapper and fatal the install — the classes are
 * qualified instead.
 */

return new class() {
    /** The template variables the pre-0.6.0 installs carried */
    private const TVS = ['activitypubExclude', 'activitypubAudience', 'activitypubHashtags'];

    public function __invoke(\MODX\Revolution\modX $modx, int $action, array $options = [], array $object = [])
    {
        if ($action === (int)\xPDO\Transport\xPDOTransport::ACTION_UNINSTALL) {
            return true;
        }

        try {
            $corePath = $modx->getOption('activitypub.core_path', null,
                $modx->getOption('core_path', null, MODX_CORE_PATH) . 'components/activitypub/');
            if (is_file($corePath . 'vendor/autoload.php')) {
                require_once $corePath . 'vendor/autoload.php';
            }
            // the install context has not run the namespace bootstrap yet
            $modx->addPackage('MatDave\ActivityPub\Model', $corePath . 'src/');
            $service = $modx->services->get('activitypub');
            if (!$service instanceof \MatDave\ActivityPub\Service) {
                $service = new \MatDave\ActivityPub\Service($modx);
            }

            // nothing to migrate or remove once the template variables are gone
            if (!$modx->getCount(\MODX\Revolution\modTemplateVar::class, ['name:IN' => self::TVS])) {
                return true;
            }

            // the pass runs ahead of the transport tables vehicle, so it makes
            // sure the table it writes to exists
            if (!$service->resourceTableReady()
                && !$modx->getManager()->createObjectContainer(\MatDave\ActivityPub\Model\ResourceData::class)
            ) {
                $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, 'ActivityPub: the ap_resource table could not be created, the template variables are kept; run the upgrade again.');
                return true;
            }

            $summary = $service->migrateAllResourceTvs(false);
            $modx->log(\MODX\Revolution\modX::LOG_LEVEL_INFO, 'ActivityPub: migrated ' . $summary['migrated'] . ' resource(s) out of the template variables (' . $summary['skipped'] . ' needed no row, ' . $summary['would_migrate'] . ' dry-run).');
            if ($summary['failed'] > 0) {
                // the stored values are the only copy of the settings of the
                // failed resources, they are never destroyed unread
                $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, 'ActivityPub: ' . $summary['failed'] . ' resource(s) could not be migrated, the template variables are kept; the next successful upgrade removes them.');
                return true;
            }

            // modTemplateVar::remove() takes the template joins and the
            // stored values with the element
            foreach (self::TVS as $name) {
                $modx->getObject(\MODX\Revolution\modTemplateVar::class, ['name' => $name])?->remove();
            }
            $modx->log(\MODX\Revolution\modX::LOG_LEVEL_INFO, 'ActivityPub: removed the activitypubExclude, activitypubAudience and activitypubHashtags template variables.');
        } catch (\Throwable $e) {
            $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to migrate the ActivityPub template variables: ' . $e->getMessage() . ' — the template variables are kept.');
        }

        return true;
    }
};
