<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Model\UpdateProcessor;

class UpdateFromGrid extends UpdateProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\UpdateFromGrid;

    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.actor';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function beforeSet(): bool
    {
        // the owner and the username are the actor's identity, changes are ignored
        foreach (['user', 'username'] as $field) {
            $incoming = $this->getProperty($field);
            if ($incoming !== null && $incoming != $this->object->get($field)) {
                $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: ignoring an attempt to change the actor field '{$field}'.");
            }
            $this->unsetProperty($field);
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
        return $this->success('', $this->prepareActorRow($this->object));
    }

    private function prepareActorRow(Actor $actor): array
    {
        $row = $actor->toArray();
        unset($row['privatekey']);
        return $row;
    }
}
