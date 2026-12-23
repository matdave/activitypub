<?php

namespace MatDave\ActivityPub\Processors\Inbound;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\AccountPosts;
use MatDave\ActivityPub\Utils\InboundModeration;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;
use MODX\Revolution\modResource;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;
use xPDO\Om\xPDOQuery;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList {
        prepareQueryBeforeCount as prepareQueryBeforeCountFromGrid;
    }

    public $classKey = Inbound::class;
    public string $alias = 'Inbound';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    private bool $moderateAccountList = false;

    public $leftJoin = [
        modResource::class => 'Resource',
    ];

    public $dynamicFilter = [
        'type' => 'type',
        'query' => ['actor:LIKE', 'OR:target:LIKE'],
        'resource' => 'resource',
    ];

    /**
     * `owner` scopes the list to the posts of one local actor; `since` only
     * shows rows at or after a timestamp. The resource-edit tab keeps using
     * the single `resource` filter, untouched.
     *
     * An account-only caller is pinned to their own actor id; the sentinel -1
     * resolves to no resources, so a caller without an actor reads nothing.
     */
    public function initialize()
    {
        $requestedOwner = $this->getProperty('owner');
        $scope = Permissions::accountScope($this->modx, Permissions::VIEW_INBOUND);
        $this->moderateAccountList = (is_numeric($requestedOwner) && (int)$requestedOwner > 0)
            || ($scope !== null && !Permissions::has($this->modx, Permissions::MODERATE_INBOUND));
        if ($scope !== null) {
            $this->setProperty('owner', $scope > 0 ? $scope : -1);
        } else {
            $owner = $this->getProperty('owner');
            if (!is_numeric($owner)) {
                $this->unsetProperty('owner');
            }
        }

        return parent::initialize();
    }

    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $c = $this->prepareQueryBeforeCountFromGrid($c);

        $owner = (int)$this->getProperty('owner');
        if ($owner > 0) {
            $account = new AccountPosts($this->modx);
            [$resources, , $statuses] = $account->scopes($owner, '');
            if ($resources === [] && $statuses === []) {
                $c->where(['id' => 0]);
            } else {
                $target = [];
                if ($resources !== []) {
                    $target['resource:IN'] = $resources;
                }
                if ($statuses !== []) {
                    $target[$resources === [] ? 'status:IN' : 'OR:status:IN'] = $statuses;
                }
                // the nested group keeps the OR inside the parentheses
                $c->where([$target]);
            }
        } elseif ($owner < 0) {
            $c->where(['id' => 0]);
        }

        $since = (int)$this->getProperty('since');
        if ($since > 0) {
            $c->where(['createdon:>=' => $since]);
        }

        if ($this->moderateAccountList && $owner > 0) {
            $ids = [];
            try {
                $moderation = new InboundModeration($this->modx);
                if ($moderation->isReady()) {
                    $rows = [];
                    $resources = [];
                    $statuses = [];
                    foreach ($this->modx->getIterator(Inbound::class, clone $c) as $row) {
                        if ($row instanceof Inbound) {
                            $rows[] = $row;
                            $resources[] = (int)$row->get('resource');
                            $statuses[] = (int)$row->get('status');
                        }
                    }
                    $moderation->preloadOwners($resources, $statuses);
                    foreach ($rows as $row) {
                        if ($moderation->visible($row, $owner)) {
                            $ids[] = (int)$row->get('id');
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to moderate account interactions: ' . $e->getMessage());
                $ids = [];
            }
            $c->where($ids === [] ? ['id' => 0] : ['id:IN' => $ids]);
        }

        return $c;
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && (Permissions::has($this->modx, Permissions::VIEW_INBOUND)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }

    public function prepareRow(xPDOObject $object)
    {
        $object = parent::prepareRow($object);
        // raw payloads stay out of grid responses; serve one via a Get processor when the UI needs it
        unset($object['payload']);
        return $object;
    }
}
