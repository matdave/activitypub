<?php

namespace MatDave\ActivityPub\Model;

/**
 * A report submitted by a local actor for a remote activity or actor.
 *
 * @property integer $actor Local actor id that submitted the report
 * @property integer|null $inbound The reported inbound activity, when available
 * @property string $subject Remote actor URI
 * @property string $target Reported content URI
 * @property string $reason
 * @property string $status open, reviewed or dismissed
 * @property string $createdon
 */
class Report extends \xPDO\Om\xPDOSimpleObject
{
}