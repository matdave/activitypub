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
     *  - include_excluded: ignore the per-resource opt-out (the ActivityPub
     *          tab's exclude checkbox)
     *  - actor: the id of the actor that owns the rows, the attribution
     *           setting decides when it is empty
     *  - site_url: the base URL of the site for this run, an in-memory
     *              override that is never written to the database
     *  - allow_placeholder: write the rows even when the base URL is a
     *              placeholder (localhost, an IP address, a reserved example
     *              domain); the followers cc is left empty and nothing is
     *              federated
     *  - repair_cc: rewrite the cc of the existing rows and create nothing
     *
     * @return array the summary of the run: scanned, created,
     *               skipped_existing, skipped_excluded, skipped_template,
     *               skipped_no_actor, failed, last_id, dry_run and errors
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
        $siteUrlOverride = trim((string)($options['site_url'] ?? ''));
        $allowPlaceholder = (bool)($options['allow_placeholder'] ?? false);
        $repairCc = (bool)($options['repair_cc'] ?? false);

        $summary = [
            'scanned' => 0,
            'created' => 0,
            'skipped_existing' => 0,
            'skipped_excluded' => 0,
            'skipped_template' => 0,
            'skipped_no_actor' => 0,
            'failed' => 0,
            'last_id' => $startId,
            'dry_run' => $dryRun,
            'errors' => [],
            // the activities the run created or would have created
            'would_create' => 0,
            'details' => [],
            // the base URL of the run and what it means for the followers cc
            'site_url' => '',
            'site_url_override' => false,
            'site_url_placeholder' => false,
            'refused' => false,
            'refused_reason' => '',
            'delivery_skipped' => '',
            // the repair of the cc of the existing rows
            'repair_scanned' => 0,
            'repaired' => 0,
            'repaired_to_empty' => 0,
            'repair_failed' => 0,
            'would_repair' => 0,
            'would_repair_to_empty' => 0,
        ];

        if (!$modx) {
            $summary['errors'][] = 'the service has no MODX instance';
            return $summary;
        }

        if ((new OutboundApproval($modx))->enabled()) {
            // a backfill is a bulk publication of history; under outbound
            // approval every post must be reviewed one by one, and an
            // approval cross-posts, which a backfill never does
            $summary['refused'] = true;
            $summary['refused_reason'] = 'outbound approval enabled';
            $modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Backfill: refused while activitypub.require_approval is on; posts are federated one by one through the review queue instead.');
            return $summary;
        }

        // the base URL of the run: the override wins over the configured one
        if ($siteUrlOverride !== '') {
            $this->service->overrideSiteUrl($siteUrlOverride);
        }
        $summary['site_url'] = $this->service->siteUrl();
        $summary['site_url_override'] = $siteUrlOverride !== '';
        $summary['site_url_placeholder'] = $this->service->isPlaceholderBase();

        if (!$this->service->tablesReady()) {
            // pre-install: the tables do not exist yet, there is nothing to backfill
            $modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Backfill: the ActivityPub tables are not ready, nothing to backfill.');
            $summary['errors'][] = 'the ActivityPub tables are not ready';
            return $summary;
        }

        // a placeholder base URL cannot be advertised to a remote server: the
        // run refuses to write until the operator names the real base URL
        if ($summary['site_url_placeholder'] && !$allowPlaceholder) {
            $summary['refused'] = true;
            $summary['refused_reason'] = 'placeholder site_url';
            if (!$dryRun) {
                $modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Backfill: the site_url "' . $summary['site_url'] . '" is a placeholder, the run refuses to write the rows. Pass the base URL of the site or allow the placeholder explicitly.');
                return $summary;
            }
        }

        // a placeholder base URL has no followers collection to federate to
        if ($deliver && $summary['site_url_placeholder']) {
            $summary['delivery_skipped'] = 'placeholder site_url';
            $deliver = false;
        }

        if ($repairCc) {
            // the repair is the whole job: no resource is read, no row is created
            $this->repair($summary, $dryRun);
            $modx->log(modX::LOG_LEVEL_INFO, sprintf(
                'ActivityPub Backfill: %s%s %d rows, %d of them emptied, %d failed.',
                $dryRun ? 'dry run, ' : '',
                $dryRun ? 'would repair' : 'repaired',
                (int)($dryRun ? $summary['would_repair'] : $summary['repaired']),
                (int)($dryRun ? $summary['would_repair_to_empty'] : $summary['repaired_to_empty']),
                $summary['repair_failed']
            ));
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
            'ActivityPub Backfill: %sscanned %d, created %d, skipped %d existing, %d excluded, %d of a filtered template, %d without an actor, %d failed, last id %d.',
            $dryRun ? 'dry run, ' : '',
            $summary['scanned'],
            $summary['created'],
            $summary['skipped_existing'],
            $summary['skipped_excluded'],
            $summary['skipped_template'],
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
        $parts[] = self::siteUrlPart($summary);
        $parts[] = 'Scanned ' . (int)($summary['scanned'] ?? 0);
        $parts[] = 'created ' . (int)($summary['created'] ?? 0);
        if ($dryRun) {
            $parts[] = 'would create ' . (int)($summary['would_create'] ?? 0);
        }
        $parts[] = 'skipped_existing ' . (int)($summary['skipped_existing'] ?? 0);
        $parts[] = 'skipped_excluded ' . (int)($summary['skipped_excluded'] ?? 0);
        $parts[] = 'skipped_template ' . (int)($summary['skipped_template'] ?? 0);
        $parts[] = 'skipped_no_actor ' . (int)($summary['skipped_no_actor'] ?? 0);
        $parts[] = 'failed ' . (int)($summary['failed'] ?? 0);
        $parts[] = 'next cursor: ' . (int)($summary['last_id'] ?? 0);
        if (!empty($summary['repair_scanned'])) {
            if ($dryRun) {
                $parts[] = 'would repair ' . (int)($summary['would_repair'] ?? 0);
                $parts[] = 'would empty ' . (int)($summary['would_repair_to_empty'] ?? 0);
            } else {
                $parts[] = 'repaired ' . (int)($summary['repaired'] ?? 0);
                $parts[] = 'repaired_to_empty ' . (int)($summary['repaired_to_empty'] ?? 0);
            }
        }
        if (!empty($summary['delivery_skipped'])) {
            $parts[] = 'delivery_skipped: ' . $summary['delivery_skipped'];
        }
        if (!empty($summary['refused'])) {
            $parts[] = 'refused: ' . ($summary['refused_reason'] ?: 'placeholder site_url');
        }

        return implode(' · ', $parts);
    }

    /**
     * The base URL of a run and what it means for the followers cc.
     */
    public static function siteUrlPart(array $summary): string
    {
        $url = (string)($summary['site_url'] ?? '');
        $part = 'site_url: ' . ($url === '' ? '(empty)' : $url);
        $qualifiers = [];
        if (!empty($summary['site_url_override'])) {
            $qualifiers[] = 'override';
        }
        if (!empty($summary['site_url_placeholder'])) {
            $qualifiers[] = 'placeholder — followers cc omitted';
        }
        if ($qualifiers !== []) {
            $part .= ' (' . implode(', ', $qualifiers) . ')';
        }
        return $part;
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
            // the per-resource opt-out of ap_resource: a missing row is the
            // default state, not excluded
            if (!$includeExcluded && $this->isExcluded($resource)) {
                $summary['skipped_excluded']++;
                return;
            }

            // the activitypub.templates filter always applies during a
            // backfill: publication is gated exactly like the plugin gates
            // it, and include_excluded governs the opt-out only
            if (!$this->service->templateAllowed((int)$resource->get('template'))) {
                $summary['skipped_template']++;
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

            // the row stores the content signature of the resource, so a
            // later manager save that changes nothing federates nothing
            $settings = $this->service->resourceSettings($resource);
            $tags = $settings !== null
                ? ActivityBuilder::decodeTags((string)$settings->get('hashtags'))
                : [];
            $contentHash = (new ActivityBuilder($modx))->contentSignature(
                $resource,
                Service::AUDIENCE_PUBLIC,
                $tags
            );
            $activity = $this->service->createActivityRow(
                $resourceId,
                $owner,
                ActivityBuilder::ACTION_CREATE,
                ActivityBuilder::OBJECT_TYPE,
                Service::AUDIENCE_PUBLIC,
                $contentHash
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
            // backfill never cross-posts: only posts published after linking do
            foreach ($this->service->publishActivity($activity, $owner, false) as $inbox => $result) {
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
     * Rewrite the cc of the existing rows: the followers collection of the
     * actor with the effective base URL, or an empty list when the base URL
     * is a placeholder. No other column of a row is touched and no row is
     * created, so a backfill that wrote a bogus followers URL is repaired
     * without a second pass over the resources.
     *
     * A dry run reports the rows it would rewrite and writes nothing.
     */
    private function repair(array &$summary, bool $dryRun = false): void
    {
        $modx = $this->service->modx;

        foreach ($modx->getIterator(Activity::class) as $row) {
            $summary['repair_scanned']++;
            $actor = $modx->getObject(Actor::class, ['id' => (int)$row->get('actor')]);
            if (!$actor) {
                $summary['repair_failed']++;
                $this->addError($summary, 'the activity ' . $row->get('id') . ' has no actor, its cc was not repaired');
                continue;
            }

            // the shared implementation of the cc: the followers collection of
            // the actor, or an empty list when the base URL is a placeholder
            $target = $this->service->followersAudience($actor);
            $current = json_decode((string)$row->get('cc'), true);
            if (is_array($current) && $current === $target) {
                continue;
            }

            if ($dryRun) {
                $summary[$target === [] ? 'would_repair_to_empty' : 'would_repair']++;
                continue;
            }

            $row->set('cc', json_encode($target));
            if (!$row->save()) {
                $summary['repair_failed']++;
                $this->addError($summary, 'the activity ' . $row->get('id') . ' could not be saved');
                continue;
            }
            if ($target === []) {
                $summary['repaired_to_empty']++;
            } else {
                $summary['repaired']++;
            }
        }
    }

    /**
     * The per-resource opt-out of ap_resource: an excluded resource is
     * skipped. A missing row is the default state: not excluded — there is
     * no migration to fall back to.
     */
    private function isExcluded(modResource $resource): bool
    {
        $row = $this->service->resourceSettings($resource);
        return $row !== null && (int)$row->get('exclude') === 1;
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
