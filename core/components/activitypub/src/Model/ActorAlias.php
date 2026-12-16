<?php
namespace MatDave\ActivityPub\Model;

use xPDO\xPDO;

/**
 * Class ActorAlias
 *
 * A username an actor used before it was renamed. Alias rows are the
 * permanent reservation of a retired name: they outlive the actor (the purge
 * never removes them), they resolve to the owning actor, and no actor can
 * take the name again. The URI of an alias is built through
 * Service::ownerUriFor(), exactly like the canonical one.
 *
 * @property integer $actor Local ap_actor id that once owned the name
 * @property string $username The retired username
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class ActorAlias extends \xPDO\Om\xPDOSimpleObject
{
}
