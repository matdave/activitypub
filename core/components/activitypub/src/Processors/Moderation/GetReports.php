<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Report;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOQuery;

class GetReports extends GetListProcessor
{
    public $classKey = Report::class;
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::MODERATE_INBOUND);
    }

    public function initialize()
    {
        $status = $this->getProperty('status', '');
        if (!in_array($status, ['', 'open', 'reviewed', 'dismissed'], true)) {
            return 'Invalid report status.';
        }
        $sort = $this->getProperty('sort', 'createdon');
        if (!in_array($sort, ['id', 'actor', 'createdon', 'status'], true)) {
            return 'Invalid sort field.';
        }
        $dir = $this->getProperty('dir', 'DESC');
        if (!is_string($dir) || !in_array(strtoupper($dir), ['ASC', 'DESC'], true)) {
            return 'Invalid sort direction.';
        }
        $this->setProperty('dir', strtoupper($dir));
        $limit = $this->getProperty('limit', 20);
        $start = $this->getProperty('start', 0);
        if ((!is_string($limit) && !is_int($limit)) || !preg_match('/^[0-9]+$/', (string)$limit)
            || (int)$limit < 1 || (int)$limit > 100
            || (!is_string($start) && !is_int($start)) || !preg_match('/^[0-9]+$/', (string)$start)
            || filter_var($start, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        ) {
            return 'Invalid pagination.';
        }
        $this->unsetProperty('sortAlias');
        return parent::initialize();
    }

    public function prepareQueryBeforeCount(xPDOQuery $query)
    {
        $status = $this->getProperty('status', '');
        if ($status !== '') {
            $query->where(['status' => $status]);
        }
        return $query;
    }
}