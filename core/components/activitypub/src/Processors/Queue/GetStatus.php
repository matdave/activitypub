<?php

namespace MatDave\ActivityPub\Processors\Queue;

use MatDave\ActivityPub\Model\Delivery;
use MatDave\ActivityPub\Service;
use MODX\Revolution\Processors\Processor;
use Throwable;

/**
 * The delivery queue health probe behind the manager banner.
 *
 * A retry that keeps failing turns dead after five attempts (about 90
 * minutes of backoff), so a live pending/sending row older than STALE_AFTER
 * proves the cron worker never ran or cannot claim. Before the table exists
 * the probe reports the queue as unavailable instead of failing: a missing
 * install is silent, not a broken one.
 */
class GetStatus extends Processor
{
    /** A live row older than this proves the worker is not draining */
    public const STALE_AFTER = 5400;

    public $languageTopics = ['activitypub'];

    /** Test seam: the clock the row ages are measured against. */
    public ?int $now = null;

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function process()
    {
        return $this->success('', $this->status());
    }

    /**
     * @return array{stale: bool, pending: int, oldest: int|null, cron: string, queue: bool}
     */
    public function status(): array
    {
        $cron = $this->cronLine();
        if (!$this->queueAvailable()) {
            return ['stale' => false, 'pending' => 0, 'oldest' => null, 'cron' => $cron, 'queue' => false];
        }

        try {
            $pending = (int)$this->modx->getCount(Delivery::class, $this->liveRows());
            $oldest = null;
            if ($pending > 0) {
                $query = $this->liveRows();
                $query->sortby('createdon', 'ASC');
                $query->limit(1);
                foreach ($this->modx->getIterator(Delivery::class, $query) as $row) {
                    $oldest = max(0, $this->now() - (int)$row->get('createdon'));
                    break;
                }
            }
        } catch (Throwable) {
            // a probe failure must never reach the manager: no banner is safer than a broken page
            return ['stale' => false, 'pending' => 0, 'oldest' => null, 'cron' => $cron, 'queue' => false];
        }

        return [
            'stale' => $oldest !== null && $oldest >= self::STALE_AFTER,
            'pending' => $pending,
            'oldest' => $oldest,
            'cron' => $cron,
            'queue' => true,
        ];
    }

    private function liveRows(): \xPDO\Om\xPDOQuery
    {
        $query = $this->modx->newQuery(Delivery::class);
        // dead is the normal terminal outcome and sent is done: neither pins a banner
        $query->where(['status:IN' => ['pending', 'sending']]);
        return $query;
    }

    private function queueAvailable(): bool
    {
        $service = $this->modx->services?->get('activitypub');
        if (!$service instanceof Service) {
            return false;
        }
        try {
            return $service->tableExists(Delivery::class);
        } catch (Throwable) {
            return false;
        }
    }

    private function now(): int
    {
        return $this->now ?? time();
    }

    /**
     * The short crontab line the banner tells the manager to add. The path is
     * derived from the install, never a hardcoded /www.
     */
    private function cronLine(): string
    {
        $core = rtrim(
            defined('MODX_CORE_PATH')
                ? (string)MODX_CORE_PATH
                : (string)$this->modx->getOption('core_path', null, ''),
            '/'
        );
        $script = $core === ''
            ? '{core_path}/components/activitypub/cli/deliver.php'
            : $core . '/components/activitypub/cli/deliver.php';
        return '*/5 * * * * php ' . $script;
    }
}
