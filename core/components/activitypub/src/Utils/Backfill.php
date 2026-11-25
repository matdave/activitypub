<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;
use Throwable;

/**
 * Turns resources that were published before the extra was installed into
 * ActivityPub posts.
 *
 * The engine writes its rows with Service::createActivityRow(), the same
 * implementation the publish plugin uses, so a backfilled post and a
 * published one are identical.
 *
 * A run is idempotent: a resource that already has an ap_activity row is
 * skipped, and the id of the last processed resource is the cursor a resumed
 * run continues from.
 */
class Backfill
{
    /** Resources read per query, so a large site does not exhaust memory */
    private const BATCH_SIZE = 200;

    /** Error messages kept in the summary */
    private const MAX_ERRORS = 50;

    private Service $service;

    public function __construct(Service $service)
    {
        $this->service = $service;
    }

    /**
     * Backfill the published resources.
     *
     * Options:
     *  - start_id: the cursor, only resources with a greater id are read
     *  - limit: the maximum number of resources to read, 0 for all of them
     *  - context: the context key to read, '' for every context
     *  - deliver: federate the created rows, off by default
     *  - dry_run: report what would be created without writing anything
     *  - include_excluded: ignore the activitypubExclude TV
     *  - actor: the id of the actor that owns the rows, the attribution
     *           setting decides when it is empty
     *
     * @return array the summary of the run: scanned, created,
     *               skipped_existing, skipped_excluded, skipped_no_actor,
     *               failed, last_id, dry_run and errors
     */
    public function run(array $options = []): array
    {
        $modx = $this->service->modx;

        $startId = max(0, (int)($options['start_id'] ?? 0));
        $limit = max(0, (int)($options['limit'] ?? 100));
        $context = trim((string)($options['context'] ?? ''));
        $deliver = (bool)($options['deliver'] ?? false);
        $dryRun = (bool)($options['dry_run'] ?? false);
        $includeExcluded = (bool)($options['include_excluded'] ?? false);
        $actorId = (int)($options['actor'] ?? 0);

        $summary = [
            'scanned' => 0,
            'created' => 0,
            'skipped_existing' => 0,
            'skipped_excluded' => 0,
            'skipped_no_actor' => 0,
            'failed' => 0,
            'last_id' => $startId,
            'dry_run' => $dryRun,
            'errors' => [],
            // the activities the run created or would have created
            'would_create' => 0,
            'details' => [],
        ];

        if (!$modx) {
            $summary['errors'][] = 'the service has no MODX instance';
            return $summary;
        }

        if (!$this->service->tablesReady()) {
            // pre-install: the tables do not exist yet, there is nothing to backfill
            $modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Backfill: the ActivityPub tables are not ready, nothing to backfill.');
            $summary['errors'][] = 'the ActivityPub tables are not ready';
            return $summary;
        }

        $actor = null;
        if ($actorId > 0) {
            $actor = $modx->getObject(Actor::class, ['id' => $actorId]);
            if (!$actor) {
                $modx->log(modX::LOG_LEVEL_WARN, "ActivityPub Backfill: there is no actor with the id {$actorId}, nothing to backfill.");
                $summary['errors'][] = "there is no actor with the id {$actorId}";
                return $summary;
            }
        }

        $remaining = $limit;
        while (true) {
            $batchSize = $remaining > 0 ? min(self::BATCH_SIZE, $remaining) : self::BATCH_SIZE;
            $resources = $this->resources($summary['last_id'], $context, $batchSize);
            if ($resources === []) {
                break;
            }
            foreach ($resources as $resource) {
                $this->process($resource, $actor, $includeExcluded, $deliver, $dryRun, $summary);
            }
            $remaining -= count($resources);
            if (count($resources) < $batchSize || ($limit > 0 && $remaining <= 0)) {
                break;
            }
        }

        $modx->log(modX::LOG_LEVEL_INFO, sprintf(
            'ActivityPub Backfill: %sscanned %d, created %d, skipped %d existing, %d excluded, %d without an actor, %d failed, last id %d.',
            $dryRun ? 'dry run, ' : '',
            $summary['scanned'],
            $summary['created'],
            $summary['skipped_existing'],
            $summary['skipped_excluded'],
            $summary['skipped_no_actor'],
            $summary['failed'],
            $summary['last_id']
        ));

        return $summary;
    }

    /**
     * The one-line summary of a run, shared by the snippet and the CLI.
     */
    public static function summaryLine(array $summary): string
    {
        $dryRun = !empty($summary['dry_run']);
        $parts = [];
        if ($dryRun) {
            $parts[] = 'Dry run';
        }
        $parts[] = 'Scanned ' . (int)($summary['scanned'] ?? 0);
        $parts[] = 'created ' . (int)($summary['created'] ?? 0);
        if ($dryRun) {
            $parts[] = 'would create ' . (int)($summary['would_create'] ?? 0);
        }
        $parts[] = 'skipped_existing ' . (int)($summary['skipped_existing'] ?? 0);
        $parts[] = 'skipped_excluded ' . (int)($summary['skipped_excluded'] ?? 0);
        $parts[] = 'skipped_no_actor ' . (int)($summary['skipped_no_actor'] ?? 0);
        $parts[] = 'failed ' . (int)($summary['failed'] ?? 0);
        $parts[] = 'next cursor: ' . (int)($summary['last_id'] ?? 0);

        return implode(' · ', $parts);
    }

    /**
     * The published resources after the cursor, oldest first.
     *
     * @return modResource[]
     */
    private function resources(int $afterId, string $context, int $limit): array
    {
        $modx = $this->service->modx;

        $criteria = [
            'published' => 1,
            'deleted' => 0,
            'id:>' => $afterId,
        ];
        if ($context !== '') {
            $criteria['context_key'] = $context;
        }

        $query = $modx->newQuery(modResource::class);
        $query->where($criteria);
        $query->sortby('id', 'ASC');
        $query->limit($limit);

        $resources = [];
        foreach ($modx->getIterator(modResource::class, $query) as $resource) {
            $resources[] = $resource;
        }

        return $resources;
    }

    /**
     * Backfill one resource. A failing resource is counted and logged, it
     * never aborts the run.
     */
    private function process(
        modResource $resource,
        ?Actor $actor,
        bool $includeExcluded,
        bool $deliver,
        bool $dryRun,
        array &$summary
    ): void {
        $modx = $this->service->modx;
        $resourceId = (int)$resource->get('id');

        $summary['scanned']++;
        if ($resourceId > $summary['last_id']) {
            $summary['last_id'] = $resourceId;
        }

        try {
            if (!$includeExcluded && $this->isExcluded($resource)) {
                $summary['skipped_excluded']++;
                return;
            }

            // a resource that was already published has its row
            if ($modx->getCount(Activity::class, ['resource' => $resourceId]) > 0) {
                $summary['skipped_existing']++;
                return;
            }

            $owner = $actor ?? $this->service->resolveActor((int)$resource->get('createdby'));
            if (!$owner) {
                $summary['skipped_no_actor']++;
                return;
            }

            if ($dryRun) {
                $summary['would_create']++;
                $summary['details'][] = [
                    'id' => $resourceId,
                    'pagetitle' => (string)$resource->get('pagetitle'),
                ];
                return;
            }

            $activity = $this->service->createActivityRow(
                $resourceId,
                $owner,
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::OBJECT_TYPE
            );
            if (!$activity) {
                $summary['failed']++;
                $this->addError($summary, 'the activity for resource ' . $resourceId . ' could not be saved');
                return;
            }
            $summary['created']++;
            $summary['would_create']++;

            if (!$deliver) {
                return;
            }
            // the delivery budget is per activity, an exhausted budget is
            // logged by the delivery and never aborts the backfill
            foreach ($this->service->publishActivity($activity, $owner) as $inbox => $result) {
                if (empty($result['ok'])) {
                    $this->addError($summary, 'the delivery to ' . $inbox . ' failed: ' . ($result['error'] ?? 'unknown error'));
                }
            }
        } catch (Throwable $e) {
            $summary['failed']++;
            $this->addError($summary, 'resource ' . $resourceId . ': ' . $e->getMessage());
            $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Backfill: unable to backfill resource ' . $resourceId . ': ' . $e->getMessage());
        }
    }

    /**
     * The activitypubExclude TV opt-out with the truthiness of the publish
     * plugin: '1', 'on' and 'true' exclude, '0', '' and a missing TV include.
     */
    private function isExcluded(modResource $resource): bool
    {
        return (bool)$resource->getTVValue('activitypubExclude');
    }

    /**
     * Keep an error message in the summary, the list is capped.
     */
    private function addError(array &$summary, string $message): void
    {
        if (count($summary['errors']) >= self::MAX_ERRORS) {
            return;
        }
        $summary['errors'][] = $message;
    }
}
