<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class Notification
 *
 * One unread review-box notification of a local actor. Rows are recorded on
 * arrival of a like, reply, share or follow and deleted when the owner marks
 * them read (all or by type) or when the triggering inbound/follower row is
 * removed.
 *
 * @property integer $actor Recipient local ap_actor id
 * @property string $type like, reply, share or follow
 * @property string $source Remote actor URI that triggered the notification
 * @property string $target Canonical target post URI, empty for a follow
 * @property integer $inbound Triggering ap_inbound id, null for a follow
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Notification extends \xPDO\Om\xPDOSimpleObject
{
}
