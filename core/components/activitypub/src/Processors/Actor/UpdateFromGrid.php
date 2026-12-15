<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Model\UpdateProcessor;

class UpdateFromGrid extends UpdateProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\UpdateFromGrid;

    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.actor';

    private ?int $originalUser = null;

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACTOR_EDIT);
    }

    public function beforeSet(): bool
    {
        $this->originalUser = (int)$this->object->get('user');

        // the username is the actor's identity, changes are ignored
        $incoming = $this->getProperty('username');
        if ($incoming !== null && $incoming != $this->object->get('username')) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: ignoring an attempt to change the actor field 'username'.");
        }
        $this->unsetProperty('username');

        // the owner may be reassigned; the group membership follows in cleanup()
        $incoming = $this->getProperty('user');
        if ($incoming === null || (int)$incoming === $this->originalUser) {
            $this->unsetProperty('user');
        } else {
            $this->setProperty('user', (int)$incoming);
        }
        // keys are generated on first federation use, never accepted from a request
        foreach (['privatekey', 'publickey', 'createdon', 'id'] as $field) {
            $this->unsetProperty($field);
        }
        // the soft-delete state is owned by the delete action and the purge,
        // a grid save must never silently restore or delete an actor
        $this->unsetProperty('deletedon');

        $type = (string)$this->getProperty('type', '');
        if ($type !== '') {
            if (!in_array($type, Service::ACTOR_TYPES, true)) {
                $this->addFieldError('type', $this->modx->lexicon('activitypub.actor_err_type'));
                return false;
            }
        } else {
            $this->unsetProperty('type');
        }
        $this->setCheckbox('manuallyApprovesFollowers');

        return !$this->hasErrors();
    }

    public function cleanup(): array
    {
        $newUser = (int)$this->object->get('user');
        if ($this->originalUser !== null && $newUser !== $this->originalUser) {
            $this->syncOwnerChange($this->originalUser, $newUser);
        }
        return $this->success('', $this->prepareActorRow($this->object));
    }

    private function syncOwnerChange(int $oldUser, int $newUser): void
    {
        // the unique index forbids a second actor, but only drop the old
        // membership when no other actor still points at that user
        if ($oldUser > 0 && !$this->modx->getCount(Actor::class, ['user' => $oldUser])) {
            Permissions::syncActorMembership($this->modx, $oldUser, false);
        }
        Permissions::syncActorMembership($this->modx, $newUser, true);
    }

    private function prepareActorRow(Actor $actor): array
    {
        $row = $actor->toArray();
        unset($row['privatekey']);
        return $row;
    }
}
