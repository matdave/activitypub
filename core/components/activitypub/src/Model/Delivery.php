<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class Delivery
 *
 * One queued outbound delivery to one inbox. The payload is the exact JSON
 * frozen at enqueue time; the signing key is read from the actor row at send
 * time.
 *
 * @property integer|null $activity ap_activity id that produced the payload
 * @property integer $actor ap_actor id whose key signs the payload
 * @property string $recipient remote actor URI that resolved to the inbox
 * @property string $inbox inbox URL the payload is POSTed to
 * @property string $payload exact JSON document, sent verbatim on retries
 * @property string $status pending, sending, sent or dead
 * @property integer $attempts failed attempts so far
 * @property integer $nextattempt unix ts before which the row is not due
 * @property integer|null $lockeduntil unix ts the processing lease expires
 * @property integer|null $laststatus last HTTP status seen
 * @property string|null $lasterror last transport or HTTP error
 * @property integer $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Delivery extends \xPDO\Om\xPDOSimpleObject
{
}
