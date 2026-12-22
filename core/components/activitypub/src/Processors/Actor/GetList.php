<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\User;
use MatDave\ActivityPub\Service;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;
use xPDO\Om\xPDOQuery;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList {
        prepareQueryBeforeCount as packagePrepareQueryBeforeCount;
    }

    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'username';
    public $defaultSortDirection = 'ASC';

    public $leftJoin = [
        User::class => 'User'
    ];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    /**
     * The grid hides soft-deleted actors by default; the explicit
     * `showdeleted=1` connector property lists them alongside the active
     * ones. A pre-upgrade table has no deletedon column, so the filter is
     * skipped and every actor stays visible.
     */
    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $c = $this->packagePrepareQueryBeforeCount($c);
        $this->dropEmptyTraitCondition($c);

        $service = $this->modx->services->has('activitypub')
            ? $this->modx->services->get('activitypub')
            : null;
        if ($service instanceof Service && $service->actorSoftDeleteReady() && !$this->getProperty('showdeleted')) {
            $c->where(['deletedon' => null]);
        }
        return $c;
    }

    /**
     * The package trait always calls where([]), which xPDO records as an
     * empty parsed group; a following where() then compiles to "( AND ... )".
     */
    private function dropEmptyTraitCondition(xPDOQuery $c): void
    {
        foreach ($c->query['where'] as $group => $conditions) {
            $conditions = array_values(array_filter($conditions));
            if ($conditions === []) {
                unset($c->query['where'][$group]);
            } else {
                $c->query['where'][$group] = $conditions;
            }
        }
    }

    public function prepareRow(xPDOObject $object)
    {
        $raw = $object->toArray('', true);
        $object->set('raw_icon', (string)($raw['icon'] ?? ''));
        $object = parent::prepareRow($object);
        unset($object['privatekey']);
        // the joined user row is identity only, never ship credential columns
        unset($object['user_password'], $object['user_cachepwd'], $object['user_remote_key'], $object['user_remote_data']);
        return $object;
    }
}
