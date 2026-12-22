<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Utils\StatusAttachments;

/**
 * The full content of one of the caller's own statuses for the edit form. The
 * list serves only an excerpt; this detail read is ownership checked, so a
 * forged id of another actor is not_found.
 */
class Get extends Base
{
    public function process()
    {
        $statusId = $this->statusId();
        if ($statusId <= 0) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_ns'));
        }
        $status = $this->ownStatus($statusId);
        if (!$status instanceof Status) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_nfs'));
        }
        $service = $this->service();
        if ($service !== null && $service->statusDeleted($statusId, (int)$status->get('actor'))) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_nfs'));
        }

        return $this->success('', [
            'id' => $statusId,
            'content' => (string)$status->get('content'),
            'attachments' => StatusAttachments::fromStored($status->get('attachments')),
            'audience' => (string)$status->get('audience'),
            'createdon' => (int)$status->get('createdon'),
            'editedon' => (int)$status->get('editedon'),
        ]);
    }
}
