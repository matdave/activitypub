<?php

namespace MatDave\ActivityPub\Processors\User;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\User;
use MODX\Revolution\modUserProfile;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;
use xPDO\Om\xPDOQuery;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList {
        prepareQueryBeforeCount as traitPrepareQueryBeforeCount;
    }

    public $classKey = User::class;
    public string $alias = 'User';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'username';
    public $defaultSortDirection = 'ASC';

    public $leftJoin = [
        modUserProfile::class => 'Profile',
        Actor::class => 'Actor',
    ];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $c = $this->traitPrepareQueryBeforeCount($c);
        // only users that do not have an actor yet are offerable
        $c->where(['Actor.id' => null]);
        $query = (string)$this->getProperty('query', '');
        if ($query !== '') {
            $c->where(['username:LIKE' => "%{$query}%", 'OR:Profile.fullname:LIKE' => "%{$query}%"]);
        }
        return $c;
    }

    public function prepareRow(xPDOObject $object)
    {
        $row = parent::prepareRow($object);
        // combos carry just the identity, never the user credential columns
        return [
            'id' => $row['id'],
            'username' => $row['username'] ?? '',
            'fullname' => $row['profile_fullname'] ?? '',
        ];
    }
}
