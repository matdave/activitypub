<?php

namespace MatDave\ActivityPub\Model;

/**
 * A local actor's mute of a remote actor.
 *
 * @property integer $actor Local actor id
 * @property string $remote Remote actor URI
 * @property string $createdon
 */
class Mute extends \xPDO\Om\xPDOSimpleObject
{
}