<?php

namespace MatDave\ActivityPub\Processors\Follower;

use MatDave\ActivityPub\Model\Follower;
use MODX\Revolution\Processors\Model\GetListProcessor;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList;

    public $classKey = Follower::class;
    public string $alias = 'Follower';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $dynamicFilter = [
        'actor' => 'actor',
        'query' => ['user:LIKE'],
        'approved' => 'approved',
        // approved is a NOT NULL boolean, so "not approved" is the pending set
        'pending' => 'approved:!=',
    ];

    /**
     * The grid sends approved=1 (approved), approved=0 (pending) or an empty
     * value (all). The GetList trait skips empty() values, so 0 travels as
     * the pending flag; any other value is dropped and filters nothing.
     */
    public function initialize()
    {
        $approved = $this->getProperty('approved');
        $approved = is_scalar($approved) ? (string)$approved : '';
        $this->setProperty('pending', '');
        if ($approved === '0') {
            $this->setProperty('approved', '');
            $this->setProperty('pending', 1);
        } elseif ($approved !== '1') {
            $this->setProperty('approved', '');
        }

        return parent::initialize();
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }
}
