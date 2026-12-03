<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class Outbound
 *
 * One outbound Like/Boost (Announce) this site sent to a remote post.
 *
 * @property integer $actor Local ap_actor id that sent the activity
 * @property string $type Like or Announce
 * @property string $object Canonical URI of the remote object
 * @property string $remoteactor URI of the remote actor attributed to the object
 * @property string $payload Exact JSON of the sent activity, the Undo embeds it verbatim
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Outbound extends \xPDO\Om\xPDOSimpleObject
{
}
