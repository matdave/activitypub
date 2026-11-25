<?php
/**
 * Backfill the ActivityPub posts of the resources that were published before
 * the extra was installed.
 *
 * The snippet runs the same engine as cli/backfill.php, so both produce the
 * same rows. It is safe to run from a cron job (MODX runs snippets there) and
 * from the snippet editor: it uses the component service, never a manager
 * only API.
 *
 * Properties:
 *   start_id         the cursor, only resources with a greater id are read
 *   limit            the number of resources to read, 0 for all of them
 *   context          the context key to read, empty for every context
 *   deliver          federate the created rows, off by default
 *   dry_run          report what would be created, write nothing
 *   include_excluded ignore the activitypubExclude TV
 *
 * @var modX $modx
 * @var array $scriptProperties
 */

if (!$modx->services->has('activitypub')) {
    return 'ActivityPub: the service is not available.';
}
$service = $modx->services->get('activitypub');
if (!$service instanceof \MatDave\ActivityPub\Service) {
    return 'ActivityPub: the service is not available.';
}

$scriptProperties = is_array($scriptProperties ?? null) ? $scriptProperties : [];
$property = static function (string $name, $default) use ($scriptProperties) {
    if (!array_key_exists($name, $scriptProperties) || $scriptProperties[$name] === null || $scriptProperties[$name] === '') {
        return $default;
    }
    return $scriptProperties[$name];
};

$summary = (new \MatDave\ActivityPub\Utils\Backfill($service))->run([
    'start_id' => (int)$property('start_id', 0),
    'limit' => (int)$property('limit', 100),
    'context' => trim((string)$property('context', '')),
    'deliver' => (bool)(int)$property('deliver', 0),
    // the dry run is the safer default: the snippet reports first, writes later
    'dry_run' => (bool)(int)$property('dry_run', 1),
    'include_excluded' => (bool)(int)$property('include_excluded', 0),
]);

$summaryLine = \MatDave\ActivityPub\Utils\Backfill::summaryLine($summary);
if ($summary['errors'] === []) {
    return $summaryLine;
}

return $summaryLine . ' · errors: ' . implode('; ', $summary['errors']);
