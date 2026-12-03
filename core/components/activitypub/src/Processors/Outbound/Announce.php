<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Actor;

class Announce extends Like
{
    protected function send(\MatDave\ActivityPub\Service $service, Actor $actor, string $objectUrl): array
    {
        return $service->sendAnnounce($actor, $objectUrl);
    }
}
