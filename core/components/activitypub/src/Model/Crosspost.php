<?php
namespace MatDave\ActivityPub\Model;

/**
 * Class Crosspost
 *
 * The durable cross-post queue: one row per actor, service, kind and target
 * (a resource id or a status id). `remoteid`/`remoteurl` are the Mastodon
 * status the queue created; `action` is the operation the row still has to
 * perform (create, update or delete); `state` is pending, sent, failed or
 * dead. No secret or token is ever stored here.
 *
 * @property integer $actor
 * @property string $service
 * @property string $kind
 * @property integer $target
 * @property string $action
 * @property string|null $remoteid
 * @property string|null $remoteurl
 * @property string $state
 * @property integer $attempts
 * @property integer $nextattempt
 * @property integer|null $lockeduntil
 * @property integer|null $laststatus
 * @property string|null $lasterror
 * @property integer $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Crosspost extends \xPDO\Om\xPDOSimpleObject
{
}
