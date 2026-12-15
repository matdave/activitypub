<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;
use xPDO\Om\xPDOQuery;

/**
 * The caller's own statuses, newest first. The list carries an excerpt, never
 * the full content (the edit form reads it through Status\Get), and it leaves
 * out everything retracted by a Delete row. The actor is pinned before the
 * request filter is read: an account-only caller cannot ask for another actor
 * and a caller without an actor reads nothing.
 */
class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList {
        prepareQueryBeforeCount as packagePrepareQueryBeforeCount;
    }

    /** The excerpt length of a status row */
    public const EXCERPT_LENGTH = 160;

    public $classKey = Status::class;
    public string $alias = 'Status';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $dynamicFilter = [
        'actor' => 'actor',
    ];

    public function initialize()
    {
        $actorId = Permissions::accountActorId($this->modx);
        $this->setProperty('actor', $actorId ?? -1);

        return parent::initialize();
    }

    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $c = $this->packagePrepareQueryBeforeCount($c);
        $deleted = $this->deletedIds((int)$this->getProperty('actor'));
        if ($deleted !== []) {
            $c->where(['id:NOT IN' => $deleted]);
        }
        return $c;
    }

    public function prepareRow(xPDOObject $object)
    {
        $row = parent::prepareRow($object);
        $row['excerpt'] = self::excerpt((string)($row['content'] ?? ''));
        unset($row['content']);
        $row['deleted'] = 0;

        return $row;
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACCOUNT);
    }

    /**
     * The status ids of the actor that a Delete row retracted. A Delete is
     * final (the service refuses an update afterwards), so the presence of the
     * row is enough.
     *
     * @return int[]
     */
    private function deletedIds(int $actorId): array
    {
        if ($actorId <= 0) {
            return [];
        }
        $c = $this->modx->newQuery(Activity::class);
        $c->where([
            'actor' => $actorId,
            'action' => ActivityBuilder::ACTION_DELETE,
            'status:>' => 0,
        ]);
        $ids = [];
        foreach ($this->modx->getCollection(Activity::class, $c) as $row) {
            $ids[] = (int)$row->get('status');
        }
        return array_values(array_unique($ids));
    }

    /** One line of plain text, shortened for the grid. */
    public static function excerpt(string $content, int $limit = self::EXCERPT_LENGTH): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $content));
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $limit, 'UTF-8')) . '...';
    }
}
