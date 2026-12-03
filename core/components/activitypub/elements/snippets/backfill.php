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
 *   start_id          the cursor, only resources with a greater id are read
 *   limit             the number of resources to read, 0 for all of them
 *   context           the context key to read, empty for every context
 *   deliver           federate the created rows, off by default
 *   dry_run           report what would be created, write nothing
 *   include_excluded  ignore the per-resource opt-out (the ActivityPub tab
 *                     of the resource)
 *   site_url          the base URL of the site, e.g. https://example.tld; the
 *                     override applies to this run only and is never written
 *                     to the database
 *   allow_placeholder write the rows even when the base URL is a placeholder
 *   repair_cc         rewrite the cc of the existing rows, no new rows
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
    'site_url' => trim((string)$property('site_url', '')),
    'allow_placeholder' => (bool)(int)$property('allow_placeholder', 0),
    'repair_cc' => (bool)(int)$property('repair_cc', 0),
]);

$parts = [\MatDave\ActivityPub\Utils\Backfill::summaryLine($summary)];
if (!empty($summary['refused'])) {
    $parts[] = 'refused: the site_url "' . $summary['site_url'] . '" is a placeholder, pass &site_url=`https://your-domain.tld` (or &allow_placeholder=`1` to write the rows anyway)';
}
if ($summary['errors'] !== []) {
    $parts[] = 'errors: ' . implode('; ', $summary['errors']);
}

return implode(' · ', $parts);
