<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;

/**
 * Retract one of the caller's own statuses with a federated Tombstone. A
 * foreign or missing id answers not_found. A status that is already deleted
 * answers a clear success without writing or delivering a second Delete.
 */
class Delete extends Base
{
    public function process()
    {
        $actor = $this->ownActor();
        if (!$actor instanceof Actor) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_no_actor'));
        }
        $service = $this->service();
        if ($service === null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_service'));
        }

        $statusId = $this->statusId();
        if ($statusId <= 0) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_ns'));
        }
        $status = $this->ownStatus($statusId);
        if (!$status instanceof Status) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_nfs'));
        }

        if ($service->statusDeleted($statusId, (int)$actor->get('id'))) {
            return $this->success($this->modx->lexicon('activitypub.status.msg_already_deleted'), [
                'id' => $statusId,
                'deleted' => true,
                'already' => true,
            ]);
        }

        $deleted = $service->deleteStatus((int)$actor->get('id'), $service->ownerUri($actor), $statusId);
        if ($deleted === null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_save'));
        }

        return $this->success($this->modx->lexicon('activitypub.status.msg_deleted'), [
            'id' => $statusId,
            'deleted' => true,
            'already' => false,
        ]);
    }
}
