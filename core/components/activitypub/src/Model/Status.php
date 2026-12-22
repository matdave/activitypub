<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class Status
 *
 * A standalone ad-hoc post (not backed by a MODX resource). The raw plain
 * text is stored here; rendering, mention/hashtag resolution and federation
 * JSON live in Utils\StatusContent and Utils\ActivityBuilder.
 *
 * @property integer $actor Local ap_actor id that owns the status
 * @property string $content Raw plain text exactly as submitted
 * @property string|null $attachments JSON list of media URLs and descriptions
 * @property string $audience public, unlisted or followers
 * @property string $createdon
 * @property string $editedon
 *
 * @package MatDave\ActivityPub\Model
 */
class Status extends \xPDO\Om\xPDOSimpleObject
{
}
