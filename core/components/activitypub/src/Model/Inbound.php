<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class Inbound
 *
 * One stored inbound activity delivered to an inbox.
 *
 * @property string $actor Remote actor URI that sent the activity
 * @property string $type Activity type (Create, Like, Announce, ...)
 * @property string $remoteid Remote activity id URI, when the sender provided one
 * @property string $target URI the activity targets (object/inReplyTo), when present
 * @property integer $resource Local modResource the activity resolved to, when any
 * @property integer $status Local ap_status the activity resolved to, when any
 * @property boolean $approved Whether local moderation permits the activity to be shown
 * @property string $payload Raw JSON of the received activity
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Inbound extends \xPDO\Om\xPDOSimpleObject
{
}
