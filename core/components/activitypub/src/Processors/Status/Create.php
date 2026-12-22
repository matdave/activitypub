<?php

namespace MatDave\ActivityPub\Processors\Status;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Utils\StatusAttachments;
use MatDave\ActivityPub\Utils\StatusContent;

/**
 * Create a standalone status as the caller's own actor. The actor is resolved
 * from ap_actor.user, never accepted from the request: an administrator who
 * owns no actor cannot post as someone else's. Content and audience are
 * validated here and again in the service; the service owns the rows and the
 * delivery.
 */
class Create extends Base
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

        $content = $this->content();
        $attachments = StatusAttachments::normalize($this->getProperty('attachments', '[]'));
        if ($attachments === false) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_attachments'));
        }
        $error = StatusContent::validate($content, $attachments);
        if ($error !== null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_' . $error, [
                'max' => StatusContent::MAX_LENGTH,
            ]));
        }
        $audience = $this->audience();
        if ($audience === null) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_audience'));
        }

        $status = $service->createStatus(
            (int)$actor->get('id'),
            $service->ownerUri($actor),
            $content,
            $audience,
            $attachments
        );
        if (!$status instanceof Status) {
            return $this->failure($this->modx->lexicon('activitypub.status.err_save'));
        }

        $statusId = (int)$status->get('id');
        return $this->success('', [
            'id' => $statusId,
            'uri' => $this->canonicalUri($actor, $statusId),
            'activity_id' => $this->activityId($actor, $statusId, 'Create'),
        ]);
    }
}
