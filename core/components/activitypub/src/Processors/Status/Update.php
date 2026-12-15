<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Utils\StatusContent;

/**
 * Update one of the caller's own statuses. A foreign or missing id answers
 * not_found before any write, and the service re-checks ownership on its own
 * query. A save that writes the same bytes and audience reports changed=false
 * so the UI never claims an update that federated nothing.
 */
class Update extends Base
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
            return $this->failure($this->modx->lexicon('activitypub.status.err_deleted'));
        }

        $content = $this->content();
        $error = StatusContent::validate($content);
        if ($error !== null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_' . $error, [
                'max' => StatusContent::MAX_LENGTH,
            ]));
        }
        $audience = $this->audience();
        if ($audience === null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_audience'));
        }

        $changed = StatusContent::hash((string)$status->get('content'), (string)$status->get('audience'))
            !== StatusContent::hash($content, $audience);

        $updated = $service->updateStatus(
            (int)$actor->get('id'),
            $service->ownerUri($actor),
            $statusId,
            $content,
            $audience
        );
        if (!$updated instanceof Status) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_save'));
        }

        return $this->success(
            $this->modx->lexicon($changed ? 'activitypub.status.msg_updated' : 'activitypub.status.msg_unchanged'),
            [
                'id' => $statusId,
                'changed' => $changed,
                'uri' => $this->canonicalUri($actor, $statusId),
            ]
        );
    }
}
