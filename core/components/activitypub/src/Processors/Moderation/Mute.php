<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Mute as MuteModel;

class Mute extends SelfService
{
    public function process()
    {
        $actor = $this->ownActorId();
        $remote = $this->getProperty('remote');
        if ($actor === null || !Input::remoteUri($this->modx, $remote)) {
            return $this->failure('Invalid actor or remote URI.');
        }
        $criteria = ['actor' => $actor, 'remote' => $remote];
        foreach ($this->modx->getIterator(MuteModel::class, $criteria) as $existing) {
            if ($existing->get('remote') === $remote) {
                return $this->success('', ['remote' => $remote, 'muted' => true]);
            }
        }
        $mute = $this->modx->newObject(MuteModel::class);
        if (!$mute) {
            return $this->failure('Unable to save mute.');
        }
        $mute->fromArray($criteria + ['createdon' => time()]);
        if (!$mute->save()) {
            return $this->failure('Unable to save mute.');
        }
        return $this->success('', ['remote' => $remote, 'muted' => true]);
    }
}