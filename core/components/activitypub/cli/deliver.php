<?php
/**
 * Retry the ActivityPub delivery queue and purge the soft-deleted actors.
 *
 * A publish enqueues one row per inbox and drains it immediately. Whatever a
 * failed or budget-skipped POST leaves behind is claimed here: the worker
 * releases expired leases, claims a batch, sends each row with the actor's
 * current key and records the outcome (sent, retry with backoff, or dead
 * after five attempts).
 *
 * After the drain, actors whose delete action stamped deletedon are purged
 * once they have no pending or sending ap_delivery row left. The row must
 * survive until then: its private key signs the retried Delete{Actor}, and
 * remotes fetch its public key to verify the signature. A purged actor takes
 * its followers and outbox rows with it. Clearing deletedon before the purge
 * restores the actor instead.
 *
 * The last step prunes resolved queue rows past the retention window
 * (activitypub.delivery_retention_days, default 30; 0 keeps them forever),
 * at most activitypub.delivery_prune_batch rows per run. Pending and sending
 * rows are never pruned.
 *
 * After the ActivityPub delivery queue, the worker drains the cross-post
 * queue to the actors' linked Mastodon accounts (its own --crosspost-limit
 * batch, its own summary counters). A cross-post failure never fails the run;
 * the row backs off and turns dead after five attempts.
 *
 * The same final step prunes the cross-post queue: sent rows after
 * activitypub.crosspost_retention_days (default 365) and dead rows after
 * activitypub.crosspost_dead_retention_days (default 30), at most
 * activitypub.crosspost_prune_batch rows of each per run. A sent row holds
 * the Mastodon status id, so pruning it ends edit/delete propagation for that
 * post (a later local edit goes dead with no_remote, a later delete writes
 * nothing).
 *
 * Usage:
 *   php core/components/activitypub/cli/deliver.php [options]
 *
 *   --limit=50             the maximum number of AP rows to claim in this run
 *   --crosspost-limit=20   the maximum number of cross-post rows to claim
 *   --purge-only           skip the queue drain and only purge eligible actors
 *   --prune-only           skip the drain and the purge and only prune resolved rows in both queues
 *   --help                 this text
 *
 * Run it from cron every five minutes: the exact crontab line is in
 * docs/federation.md and in the --help text.
 *
 * The script boots MODX the way the core does (config.core.php, the core
 * autoloader and the web context), so it needs no manager session. It exits
 * non-zero only when MODX or the service cannot be started; an empty queue
 * and a missing ap_delivery table both exit zero.
 */

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MODX\Revolution\modX;

// included by a test harness (the option and summary helpers are pure)
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

exit(runDeliver($argv));

function runDeliver(array $argv): int
{
    if (PHP_SAPI !== 'cli') {
        fwrite(STDERR, "This script must be run through the command line.\n");
        return 1;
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
        fwrite(STDERR, 'ActivityPub deliver: ' . $e->getMessage() . "\n");
        return 1;
    }
    if ($options['help']) {
        echo usage();
        $completed = true;
        return 0;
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
            fwrite(STDERR, "ActivityPub deliver: MODX is not installed, {$configFile} is missing.\n");
            return 1;
        }

        set_time_limit(0);

        $modx = modX::getInstance();
        if (!is_object($modx)) {
            fwrite(STDERR, "ActivityPub deliver: MODX could not be started.\n");
            return 1;
        }
        $modx->initialize('web', [
            'session_enabled' => false,
            'log_level' => modX::LOG_LEVEL_INFO,
        ]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ActivityPub deliver: MODX could not be started: ' . $e->getMessage() . "\n");
        return 1;
    }

    if (!$modx->services->has('activitypub')) {
        fwrite(STDERR, "ActivityPub deliver: the activitypub service is not available.\n");
        return 1;
    }
    $service = $modx->services->get('activitypub');

    // the namespace bootstrap normally adds the package; be explicit for CLI runs
    $modx->addPackage('MatDave\ActivityPub\Model', $componentPath . '/src/', null, 'MatDave\\ActivityPub\\');

    $summary = emptySummary();
    if ($options['prune-only']) {
        try {
            $summary = pruneQueue(new DeliveryQueue($modx), new CrosspostQueue($modx));
        } catch (Throwable $e) {
            fwrite(STDERR, 'ActivityPub deliver: the prune failed: ' . $e->getMessage() . "\n");
        }
        logPruned($modx, (int)$summary['pruned']);
        logCrosspostPruned($modx, (int)$summary['crosspost_pruned']);
        echo summaryLine($summary), "\n";
        $completed = true;
        return 0;
    }

    if (!$options['purge-only']) {
        try {
            $summary = (new Delivery($modx))->processQueue($options['limit']);
        } catch (Throwable $e) {
            fwrite(STDERR, 'ActivityPub deliver: the run failed: ' . $e->getMessage() . "\n");
            return 1;
        }
        try {
            $crossposts = $service instanceof Service
                ? $service->processCrossposts($options['crosspost-limit'])
                : [];
        } catch (Throwable $e) {
            fwrite(STDERR, 'ActivityPub deliver: the cross-post drain failed: ' . $e->getMessage() . "\n");
            $crossposts = [];
        }
        $summary['crosspost_released'] = (int)($crossposts['released'] ?? 0);
        $summary['crosspost_claimed'] = (int)($crossposts['claimed'] ?? 0);
        $summary['crosspost_sent'] = (int)($crossposts['sent'] ?? 0);
        $summary['crosspost_failed'] = (int)($crossposts['failed'] ?? 0);
        $summary['crosspost_dead'] = (int)($crossposts['dead'] ?? 0);
        $summary['crosspost_skipped'] = (int)($crossposts['skipped'] ?? 0);
    }

    try {
        $summary['purged'] = $service instanceof Service ? $service->purgeDeletedActors() : 0;
    } catch (Throwable $e) {
        fwrite(STDERR, 'ActivityPub deliver: the purge failed: ' . $e->getMessage() . "\n");
        $summary['purged'] = 0;
    }

    try {
        $summary['pruned'] = (new DeliveryQueue($modx))->prune();
    } catch (Throwable $e) {
        fwrite(STDERR, 'ActivityPub deliver: the prune failed: ' . $e->getMessage() . "\n");
        $summary['pruned'] = 0;
    }
    logPruned($modx, (int)$summary['pruned']);

    try {
        $summary['crosspost_pruned'] = (new CrosspostQueue($modx))->prune();
    } catch (Throwable $e) {
        fwrite(STDERR, 'ActivityPub deliver: the cross-post prune failed: ' . $e->getMessage() . "\n");
        $summary['crosspost_pruned'] = 0;
    }
    logCrosspostPruned($modx, (int)$summary['crosspost_pruned']);

    echo summaryLine($summary), "\n";
    if (!$summary['installed']) {
        fwrite(STDERR, "ActivityPub deliver: the ap_delivery table does not exist yet; the package install creates it.\n");
    }

    $completed = true;
    return 0;
}

/**
 * The command line options of the script.
 */
function parseOptions(array $argv): array
{
    $options = ['limit' => 50, 'crosspost-limit' => 20, 'purge-only' => false, 'prune-only' => false, 'help' => false];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if ($argument === '--purge-only') {
            $options['purge-only'] = true;
            continue;
        }
        if ($argument === '--prune-only') {
            $options['prune-only'] = true;
            continue;
        }
        if (!str_starts_with($argument, '--')) {
            throw new InvalidArgumentException('unknown argument "' . $argument . '"');
        }
        $parts = explode('=', substr($argument, 2), 2);
        $name = $parts[0];
        $value = $parts[1] ?? '';
        if ($name !== 'limit' && $name !== 'crosspost-limit') {
            throw new InvalidArgumentException('unknown option "--' . $name . '"');
        }
        $options[$name] = max(1, (int)$value);
    }
    if ($options['purge-only'] && $options['prune-only']) {
        throw new InvalidArgumentException('--purge-only and --prune-only cannot be combined');
    }
    return $options;
}

/**
 * The zero counters of a --purge-only or --prune-only run (no queue was
 * drained).
 */
function emptySummary(): array
{
    return [
        'installed' => true,
        'released' => 0,
        'claimed' => 0,
        'sent' => 0,
        'failed' => 0,
        'dead' => 0,
        'skipped' => 0,
        'purged' => 0,
        'pruned' => 0,
        'crosspost_released' => 0,
        'crosspost_claimed' => 0,
        'crosspost_sent' => 0,
        'crosspost_failed' => 0,
        'crosspost_dead' => 0,
        'crosspost_skipped' => 0,
        'crosspost_pruned' => 0,
    ];
}

/** The --prune-only run: prune resolved rows of both queues and report the zero drain counters. */
function pruneQueue(DeliveryQueue $queue, ?CrosspostQueue $crossposts = null): array
{
    $summary = emptySummary();
    $summary['pruned'] = $queue->prune();
    if ($crossposts !== null) {
        $summary['crosspost_pruned'] = $crossposts->prune();
    }
    return $summary;
}

/** An idle run stays silent; a real prune leaves one line. */
function logPruned(modX $modx, int $pruned): void
{
    if ($pruned > 0) {
        $modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub deliver: pruned ' . $pruned . ' resolved ap_delivery row(s).');
    }
}

/** The cross-post prune logs separately so the table is identifiable. */
function logCrosspostPruned(modX $modx, int $pruned): void
{
    if ($pruned > 0) {
        $modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub deliver: pruned ' . $pruned . ' resolved ap_crosspost row(s).');
    }
}

/**
 * The one line the cron mail and the operator read.
 */
function summaryLine(array $summary): string
{
    return sprintf(
        'ActivityPub deliver: claimed=%d sent=%d failed=%d dead=%d skipped=%d released=%d purged=%d pruned=%d crosspost_claimed=%d crosspost_sent=%d crosspost_failed=%d crosspost_dead=%d crosspost_skipped=%d crosspost_released=%d crosspost_pruned=%d',
        (int)($summary['claimed'] ?? 0),
        (int)($summary['sent'] ?? 0),
        (int)($summary['failed'] ?? 0),
        (int)($summary['dead'] ?? 0),
        (int)($summary['skipped'] ?? 0),
        (int)($summary['released'] ?? 0),
        (int)($summary['purged'] ?? 0),
        (int)($summary['pruned'] ?? 0),
        (int)($summary['crosspost_claimed'] ?? 0),
        (int)($summary['crosspost_sent'] ?? 0),
        (int)($summary['crosspost_failed'] ?? 0),
        (int)($summary['crosspost_dead'] ?? 0),
        (int)($summary['crosspost_skipped'] ?? 0),
        (int)($summary['crosspost_released'] ?? 0),
        (int)($summary['crosspost_pruned'] ?? 0),
    );
}

function usage(): string
{
    return <<<TEXT
    ActivityPub deliver: retry the outbound delivery queue, purge deleted actors and prune resolved rows.

    Usage:
      php core/components/activitypub/cli/deliver.php [options]

    Options:
      --limit=50             the maximum number of AP rows to claim in this run
      --crosspost-limit=20   the maximum number of cross-post rows to claim
      --purge-only           skip the queue drain and only purge eligible actors
      --prune-only           skip the drain and the purge and only prune resolved rows in both queues
      --help                 this text

    --purge-only and --prune-only cannot be combined; every other run drains
    the AP queue, drains the cross-post queue, purges and then prunes both
    queues.

    Run it every five minutes from cron:

      */5 * * * * php /path/to/site/core/components/activitypub/cli/deliver.php

    TEXT;
}
