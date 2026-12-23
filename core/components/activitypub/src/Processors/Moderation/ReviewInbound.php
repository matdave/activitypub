<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

class ReviewInbound extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::MODERATE_INBOUND);
    }

    public function process()
    {
        $id = Input::id($this->getProperty('id'));
        $decision = $this->getProperty('decision');
        if ($id === null || !in_array($decision, ['approve', 'hold'], true)) {
            return $this->failure('Invalid inbound ID or decision.');
        }
        $inbound = $this->modx->getObject(Inbound::class, ['id' => $id]);
        if (!$inbound instanceof Inbound) {
            return $this->failure('Inbound activity not found.');
        }
        $approved = $decision === 'approve';
        if ((bool)$inbound->get('approved') !== $approved) {
            $inbound->set('approved', $approved);
            if (!$inbound->save()) {
                return $this->failure('Unable to save inbound activity.');
            }
        }
        return $this->success('', ['id' => $id, 'approved' => $approved]);
    }
}