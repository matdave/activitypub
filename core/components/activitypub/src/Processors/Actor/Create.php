<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Model\CreateProcessor;

class Create extends CreateProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\Helper;

    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.actor';

    private ?Actor $existingActor = null;

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACTOR_CREATE);
    }

    public function process()
    {
        // a user can own one actor only: re-creating returns the existing one
        $this->existingActor = $this->findExistingActor();
        if ($this->existingActor instanceof Actor) {
            return $this->success($this->modx->lexicon('activitypub.actor_exists'), $this->prepareActorRow($this->existingActor));
        }
        return parent::process();
    }

    public function beforeSet(): bool
    {
        $userId = $this->handleInteger('user');
        if ($userId <= 0) {
            $this->addFieldError('user', $this->modx->lexicon('activitypub.user_err_ns'));
            return false;
        }
        $user = $this->modx->getObject(modUser::class, $userId);
        if (!$user instanceof modUser) {
            $this->addFieldError('user', $this->modx->lexicon('activitypub.user_err_nf'));
            return false;
        }

        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: the activitypub service is missing, cannot create an actor.');
            $this->addFieldError('user', $this->modx->lexicon('activitypub.actor_err_save'));
            return false;
        }

        $this->setProperty('username', $service->uniqueUsername($service->slugifyUsername((string)$user->get('username'))));

        $type = (string)$this->getProperty('type', '');
        if ($type !== '' && !in_array($type, Service::ACTOR_TYPES, true)) {
            $this->addFieldError('type', $this->modx->lexicon('activitypub.actor_err_type'));
            return false;
        }
        $this->setProperty('type', $type === '' ? 'Person' : $type);

        $this->setProperty('fullname', mb_substr(trim((string)$this->getProperty('fullname', (string)$user->get('username'))), 0, 100));
        $this->setProperty('profile', mb_substr((string)$this->getProperty('profile', ''), 0, 255));
        $this->setProperty('icon', mb_substr((string)$this->getProperty('icon', ''), 0, 255));
        $this->setCheckbox('manuallyApprovesFollowers', true);

        // keys are generated on first federation use, never accepted from a request
        $this->unsetProperty('privatekey');
        $this->unsetProperty('publickey');
        // the soft-delete state is owned by the delete action and the purge
        $this->unsetProperty('deletedon');
        $this->setProperty('createdon', time());

        return !$this->hasErrors();
    }

    public function cleanup(): array
    {
        Permissions::syncActorMembership($this->modx, (int)$this->object->get('user'));
        return $this->success('', $this->prepareActorRow($this->object));
    }

    private function findExistingActor(): ?Actor
    {
        $userId = (int)$this->getProperty('user');
        if ($userId <= 0) {
            return null;
        }
        $actor = $this->modx->getObject(Actor::class, ['user' => $userId]);
        return $actor instanceof Actor ? $actor : null;
    }

    private function prepareActorRow(Actor $actor): array
    {
        $row = $actor->toArray();
        unset($row['privatekey']);
        return $row;
    }
}
