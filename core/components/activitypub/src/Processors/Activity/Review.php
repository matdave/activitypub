<?php

namespace MatDave\ActivityPub\Processors\Activity;

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * Approve or reject a local post held by outbound approval
 * (activitypub.require_approval). An approval names the hash of the
 * snapshot the moderator reviewed (GetPayload returns it): when the post
 * changed in between, nothing is approved and the moderator reviews again.
 */
class Review extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::MODERATE_OUTBOUND);
    }

    public function process()
    {
        $id = (int)$this->getProperty('id');
        $decision = (string)$this->getProperty('decision');
        if ($id <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
            return $this->failure($this->modx->lexicon('activitypub.review_err_invalid'));
        }
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_not_ready'));
        }
        $error = $decision === 'approve'
            ? $service->approveActivity($id, (string)$this->getProperty('hash'))
            : $service->rejectActivity($id);
        if ($error !== null) {
            return $this->failure($this->modx->lexicon('activitypub.review_err_' . $error));
        }
        return $this->success('', ['id' => $id, 'decision' => $decision]);
    }
}
