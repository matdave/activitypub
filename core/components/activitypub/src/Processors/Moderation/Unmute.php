<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Mute as MuteModel;

class Unmute extends SelfService
{
    public function process()
    {
        $actor = $this->ownActorId();
        $remote = $this->getProperty('remote');
        if ($actor === null || !Input::remoteUri($this->modx, $remote)) {
            return $this->failure('Invalid actor or remote URI.');
        }
        foreach ($this->modx->getCollection(MuteModel::class, ['actor' => $actor, 'remote' => $remote]) as $mute) {
            if ($mute->get('remote') === $remote && !$mute->remove()) {
                return $this->failure('Unable to remove mute.');
            }
        }
        return $this->success('', ['remote' => $remote, 'muted' => false]);
    }
}