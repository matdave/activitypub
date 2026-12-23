<?php

namespace MatDave\ActivityPub\Processors\Activity;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Processors\Status\GetList as StatusGetList;
use MatDave\ActivityPub\Utils\OutboundApproval;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modResource;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOQuery;
use xPDO\Om\xPDOObject;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList {
        prepareQueryBeforeCount as private traitPrepareQueryBeforeCount;
    }

    public $classKey = Activity::class;
    public string $alias = 'Activity';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $leftJoin = [
        Actor::class => 'Actor',
        modResource::class => 'Resource',
        Status::class => 'Status',
    ];

    public $dynamicFilter = [
        'actor' => 'actor',
    ];

    /**
     * An account-only caller is pinned to the actor they own before any
     * request filter is read; the sentinel -1 matches no actor, so a caller
     * without an actor reads nothing instead of everything.
     */
    public function initialize()
    {
        $scope = Permissions::accountScope($this->modx, Permissions::VIEW_ACTIVITY);
        if ($scope !== null) {
            $this->setProperty('actor', $scope > 0 ? $scope : -1);
        }

        return parent::initialize();
    }

    /**
     * review=pending lists only the posts waiting for outbound approval.
     */
    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $c = $this->traitPrepareQueryBeforeCount($c);
        if ($c instanceof xPDOQuery && $this->getProperty('review') === 'pending') {
            $c->where([
                'Activity.approved' => 0,
                'Activity.action:IN' => ['Create', 'Update'],
            ]);
        }
        return $c;
    }

    public function prepareRow(xPDOObject $object)
    {
        $review = self::reviewState($object);
        $object = parent::prepareRow($object);
        unset($object['actor_privatekey'], $object['snapshot']);
        $object['review'] = $review;
        // a status row has no resource title: serve a one-line excerpt of the
        // post instead, the full content stays out of the grid query
        $object['status_excerpt'] = StatusGetList::excerpt((string)($object['status_content'] ?? ''));
        unset($object['status_content']);
        return $object;
    }

    /**
     * The outbound approval state of a row: pending (held, waiting),
     * approved (a reviewed snapshot), unreviewed (written before approval
     * mode; hidden while it is on until approved) or '' for a row approval
     * does not hold.
     */
    public static function reviewState(xPDOObject $row): string
    {
        if (!$row instanceof Activity || !OutboundApproval::gated($row)) {
            return '';
        }
        if (!OutboundApproval::isApproved($row)) {
            return 'pending';
        }
        return OutboundApproval::decode($row->get('snapshot')) !== null ? 'approved' : 'unreviewed';
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && (Permissions::has($this->modx, Permissions::VIEW_ACTIVITY)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }
}
