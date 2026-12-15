<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * The shared gate and ownership resolution of the self-service status
 * processors. The caller can never name an actor: the actor is always the one
 * owned by the logged-in user, even for an administrator who holds the admin
 * permission. A caller without an actor writes nothing and reads nothing.
 */
abstract class Base extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACCOUNT);
    }

    protected function ownActor(): ?Actor
    {
        $actor = Permissions::accountActor($this->modx);
        return $actor instanceof Actor ? $actor : null;
    }

    protected function service(): ?Service
    {
        $service = $this->modx->services->get('activitypub');
        return $service instanceof Service ? $service : null;
    }

    /** The caller's own status row, null for a missing or foreign id. */
    protected function ownStatus(int $statusId): ?Status
    {
        $actor = $this->ownActor();
        if ($actor === null || $statusId <= 0) {
            return null;
        }
        $status = $this->modx->getObject(Status::class, [
            'id' => $statusId,
            'actor' => (int)$actor->get('id'),
        ]);
        return $status instanceof Status ? $status : null;
    }

    protected function statusId(): int
    {
        $id = $this->getProperty('id');
        return is_scalar($id) ? (int)$id : 0;
    }

    /** The raw content of the request, empty for a non-scalar payload. */
    protected function content(): string
    {
        $content = $this->getProperty('content');
        return is_string($content) ? $content : '';
    }

    /**
     * The requested audience level, null when it is not one of the known
     * levels. A missing value defaults to public, the same default the
     * resource tab and the service use.
     */
    protected function audience(): ?string
    {
        $audience = $this->getProperty('audience');
        $audience = is_string($audience) && $audience !== '' ? $audience : Service::AUDIENCE_PUBLIC;
        return in_array($audience, Service::AUDIENCES, true) ? $audience : null;
    }

    /**
     * The canonical object URI of a status: the URI of its one Create row.
     * Statuses have no HTML permalink, so this is the only public address.
     */
    protected function canonicalUri(Actor $actor, int $statusId): ?string
    {
        $create = $this->createRow($actor, $statusId);
        if (!$create instanceof Activity) {
            return null;
        }
        $service = $this->service();
        $owner = $service !== null
            ? $service->ownerUri($actor)
            : Service::ownerUriFor($this->modx, (string)$actor->get('username'));
        return ActivityBuilder::postUri($owner, (int)$create->get('id'));
    }

    protected function activityId(Actor $actor, int $statusId, string $action): ?int
    {
        $row = $this->modx->getObject(Activity::class, [
            'status' => $statusId,
            'actor' => (int)$actor->get('id'),
            'action' => $action,
        ]);
        return $row instanceof Activity ? (int)$row->get('id') : null;
    }

    private function createRow(Actor $actor, int $statusId): ?Activity
    {
        $row = $this->modx->getObject(Activity::class, [
            'status' => $statusId,
            'actor' => (int)$actor->get('id'),
            'action' => ActivityBuilder::ACTION_CREATE,
        ]);
        return $row instanceof Activity ? $row : null;
    }
}
