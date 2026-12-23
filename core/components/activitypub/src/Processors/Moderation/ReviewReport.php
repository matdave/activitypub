<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Report;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

class ReviewReport extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::MODERATE_INBOUND);
    }

    public function process()
    {
        $id = Input::id($this->getProperty('id'));
        $status = $this->getProperty('status');
        if ($id === null || !in_array($status, ['reviewed', 'dismissed'], true)) {
            return $this->failure('Invalid report ID or status.');
        }
        $report = $this->modx->getObject(Report::class, ['id' => $id]);
        if (!$report instanceof Report) {
            return $this->failure('Report not found.');
        }
        if ($report->get('status') !== $status) {
            $report->set('status', $status);
            if (!$report->save()) {
                return $this->failure('Unable to save report.');
            }
        }
        return $this->success('', ['id' => $id, 'status' => $status]);
    }
}