<?php
/**
 * Backfill the ActivityPub posts of the resources that were published before
 * the extra was installed.
 *
 * The script runs the same engine as the activitypubBackfill snippet
 * (MatDave\ActivityPub\Utils\Backfill), so both produce the same rows.
 *
 * Usage:
 *   php core/components/activitypub/cli/backfill.php [options]
 *
 *   --start-id=0        the cursor, only resources with a greater id are read
 *   --limit=100         the number of resources to read, 0 for all of them
 *   --context=          the context key to read, empty for every context
 *   --deliver           federate the created rows, off by default
 *   --dry-run           report what would be created, write nothing
 *   --include-excluded  ignore the per-resource opt-out (the ActivityPub tab
 *                       of the resource)
 *   --actor=0           the id of the actor that owns the rows, 0 lets the
 *                       activitypub.attribution setting decide
 *   --site-url=URL      the base URL of the site, e.g. https://example.tld;
 *                       the override applies to this run only and is never
 *                       written to the database
 *   --allow-placeholder  write the rows even when the base URL is a
 *                       placeholder (localhost, an IP address, a reserved
 *                       example domain): the followers cc is left empty and
 *                       nothing is federated
 *   --repair-cc         rewrite the cc of the existing rows to the followers
 *                       URL of the effective base URL, no new rows are created
 *   --help              this text
 *
 * Without --dry-run the script writes the rows. The federation is opt-in
 * with --deliver: a fresh install has no followers, and a backfill burst of
 * deliveries is rarely wanted.
 *
 * The script boots MODX the way the core does: config.core.php, the core
 * autoloader and the web context, so it needs no manager session.
 *
 * MODX derives the site_url from the incoming request when the install
 * carries no site_url of its own, so a command line run falls back to the
 * base URL of the install (http://localhost on a command line install). The
 * run refuses to write rows when that fallback is a placeholder: pass
 * --site-url= with the real base URL of the site.
 */

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Backfill;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run through the command line.\n");
    exit(1);
}

// MODX exits with 0 on its own errors, a failed run must exit 1
$completed = false;
register_shutdown_function(static function () use (&$completed): void {
    if (!$completed) {
        exit(1);
    }
});

try {
    $options = parseOptions($argv);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'ActivityPub backfill: ' . $e->getMessage() . "\n");
    exit(1);
}
if ($options['help']) {
    echo usage();
    $completed = true;
    exit(0);
}

$componentPath = dirname(__DIR__);
$modxRoot = dirname(__DIR__, 4);

try {
    require_once $componentPath . '/vendor/autoload.php';

    if (!defined('MODX_CORE_PATH')) {
        if (is_readable($modxRoot . '/config.core.php')) {
            require_once $modxRoot . '/config.core.php';
        }
        if (!defined('MODX_CORE_PATH')) {
            define('MODX_CORE_PATH', $modxRoot . '/core/');
        }
    }
    if (!defined('MODX_CONFIG_KEY')) {
        define('MODX_CONFIG_KEY', 'config');
    }
    if (is_readable(MODX_CORE_PATH . 'vendor/autoload.php')) {
        require_once MODX_CORE_PATH . 'vendor/autoload.php';
    }

    $configFile = MODX_CORE_PATH . 'config/' . MODX_CONFIG_KEY . '.inc.php';
    if (!is_readable($configFile)) {
        fwrite(STDERR, "ActivityPub backfill: MODX is not installed, {$configFile} is missing.\n");
        exit(1);
    }

    set_time_limit(0);

    $modx = \MODX\Revolution\modX::getInstance();
    if (!is_object($modx)) {
        fwrite(STDERR, "ActivityPub backfill: MODX could not be started.\n");
        exit(1);
    }
    // the web context without a session: a backfill needs no manager
    $modx->initialize('web', [
        'session_enabled' => false,
        'log_level' => \MODX\Revolution\modX::LOG_LEVEL_INFO,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'ActivityPub backfill: MODX could not be started: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!$modx->services->has('activitypub')) {
    fwrite(STDERR, "ActivityPub backfill: the activitypub service is not available.\n");
    exit(1);
}
$service = $modx->services->get('activitypub');
if (!$service instanceof Service) {
    fwrite(STDERR, "ActivityPub backfill: the activitypub service is not available.\n");
    exit(1);
}

try {
    $summary = (new Backfill($service))->run([
        'start_id' => $options['start_id'],
        'limit' => $options['limit'],
        'context' => $options['context'],
        'deliver' => $options['deliver'],
        'dry_run' => $options['dry_run'],
        'include_excluded' => $options['include_excluded'],
        'actor' => $options['actor'],
        'site_url' => $options['site_url'],
        'allow_placeholder' => $options['allow_placeholder'],
        'repair_cc' => $options['repair_cc'],
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'ActivityPub backfill: the run failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo Backfill::summaryLine($summary), "\n";
foreach ($summary['errors'] as $error) {
    echo '  error: ', $error, "\n";
}

if (!empty($summary['refused'])) {
    fwrite(STDERR, refusalMessage($summary, (bool)$options['dry_run']));
    $completed = true;
    exit($options['dry_run'] ? 0 : 1);
}

$completed = true;
exit(0);

/**
 * The command line options of the script.
 */
function parseOptions(array $argv): array
{
    $options = [
        'start_id' => 0,
        'limit' => 100,
        'context' => '',
        'deliver' => false,
        'dry_run' => false,
        'include_excluded' => false,
        'actor' => 0,
        'site_url' => '',
        'allow_placeholder' => false,
        'repair_cc' => false,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        switch ($argument) {
            case '--help':
            case '-h':
                $options['help'] = true;
                continue 2;
            case '--deliver':
                $options['deliver'] = true;
                continue 2;
            case '--dry-run':
                $options['dry_run'] = true;
                continue 2;
            case '--include-excluded':
                $options['include_excluded'] = true;
                continue 2;
            case '--allow-placeholder':
                $options['allow_placeholder'] = true;
                continue 2;
            case '--repair-cc':
                $options['repair_cc'] = true;
                continue 2;
        }

        if (!str_starts_with($argument, '--')) {
            throw new InvalidArgumentException('unknown argument "' . $argument . '"');
        }
        $parts = explode('=', substr($argument, 2), 2);
        $name = $parts[0];
        $value = $parts[1] ?? '';
        switch ($name) {
            case 'start-id':
                $options['start_id'] = max(0, (int)$value);
                break;
            case 'limit':
                $options['limit'] = max(0, (int)$value);
                break;
            case 'context':
                $options['context'] = trim($value);
                break;
            case 'actor':
                $options['actor'] = max(0, (int)$value);
                break;
            case 'site-url':
                $options['site_url'] = trim($value);
                break;
            default:
                throw new InvalidArgumentException('unknown option "--' . $name . '"');
        }
    }

    return $options;
}

/**
 * The message of a run that refuses to write rows because the base URL of the
 * site is a placeholder.
 */
function refusalMessage(array $summary, bool $dryRun): string
{
    $siteUrl = (string)($summary['site_url'] ?? '');
    $message = "ActivityPub backfill: the site_url \"{$siteUrl}\" is a placeholder (localhost, an IP address or a reserved example domain).\n";
    if ($dryRun) {
        $message .= "A run that writes would be refused, because every actor URI, followers URL and post URL of the run would point at the wrong host.\n";
    } else {
        $message .= "The run refuses to write, because every actor URI, followers URL and post URL of the run would point at the wrong host.\n";
    }
    $message .= "MODX derives the site_url from the incoming request, and a command line run has no request: name the real base URL of the site.\n\n";
    $message .= "  php core/components/activitypub/cli/backfill.php --site-url=https://your-domain.tld\n\n";
    $message .= "To write the rows with the placeholder base anyway (the followers cc is left empty and nothing is federated):\n\n";
    $message .= "  php core/components/activitypub/cli/backfill.php --allow-placeholder\n";

    return $message;
}

/**
 * The help text of the script.
 */
function usage(): string
{
    return <<<TEXT
    ActivityPub backfill: publish the resources that were published before the extra was installed.

    Usage:
      php core/components/activitypub/cli/backfill.php [options]

    Options:
      --start-id=0        the cursor, only resources with a greater id are read
      --limit=100         the number of resources to read, 0 for all of them
      --context=          the context key to read, empty for every context
      --deliver           federate the created rows, off by default
      --dry-run           report what would be created, write nothing
      --include-excluded  ignore the per-resource opt-out (the ActivityPub tab
                          of the resource)
      --actor=0           the id of the actor that owns the rows, 0 lets the
                          activitypub.attribution setting decide
      --site-url=URL      the base URL of the site, e.g. https://example.tld.
                          The override applies to this run only: it is an
                          in-memory option and is never written to the
                          database. It drives the actor URIs, the followers
                          collection and the URLs of the posts.
      --allow-placeholder  write the rows even when the base URL is a
                          placeholder (localhost, an IP address or a reserved
                          example domain). The followers cc is left empty and
                          nothing is federated.
      --repair-cc         rewrite the cc of the existing rows to the followers
                          URL of the effective base URL (an empty cc when the
                          base URL is a placeholder). No row is created and no
                          other column of a row is touched.
      --help              this text

    Without --dry-run the script writes the rows. The federation is opt-in
    with --deliver: a fresh install has no followers, and a backfill burst of
    deliveries is rarely wanted.

    The run is idempotent: a resource that already has an ap_activity row is
    skipped, so the run can be repeated and resumed with the printed cursor.

    MODX derives the site_url from the incoming request when the install
    carries no site_url of its own, so a command line run falls back to the
    base URL of the install (http://localhost on a command line install). A
    run that writes rows refuses such a placeholder base: pass --site-url= with
    the real base URL of the site. Use --dry-run to see what a run would do.

    TEXT;
}
