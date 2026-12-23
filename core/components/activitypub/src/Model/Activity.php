<?php
namespace MatDave\ActivityPub\Model;

use DateTime;
use DateTimeZone;
use MODX\Revolution\modResource;
use xPDO\xPDO;

/**
 * Class Activity
 *
 * Exactly one of $resource (>0) or $status (>0) is set: a row federates
 * either a MODX resource or a standalone status. See Service::singleTarget().
 *
 * @property string $action
 * @property string $type
 * @property integer $resource
 * @property integer $status
 * @property integer $actor
 * @property boolean $approved
 * @property boolean $sensitive
 * @property boolean $public
 * @property string $summary
 * @property string $content
 * @property string $inReplyTo
 * @property string $contenthash
 * @property string|null $snapshot the frozen post an outbound approval reviews (JSON)
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Activity extends \xPDO\Om\xPDOSimpleObject
{

    public function parseContent(): string
    {
        $content = '';
        $resource = $this->xpdo->getObject(modResource::class, $this->resource);
        if (!empty($resource)) {
            $this->xpdo->resource = $resource;
            $this->xpdo->resourceIdentifier = $resource->get('id');
            $this->xpdo->elementCache = [];
            $content = $resource->parseContent();
        }
        return $content;
    }

    public function formatTime(string $date): string
    {
        $timezone = (string)$this->xpdo->getOption('date_timezone', [], 'UTC', true);
        try {
            $timeZone = new DateTimeZone($timezone);
        } catch (\Throwable) {
            $timeZone = new DateTimeZone('UTC');
        }
        $timestamp = strtotime($date);
        $dateTime = new DateTime();
        $dateTime->setTimestamp($timestamp === false ? 0 : $timestamp);
        $dateTime->setTimezone($timeZone);
        return $dateTime->format($dateTime::ATOM);
    }
}
