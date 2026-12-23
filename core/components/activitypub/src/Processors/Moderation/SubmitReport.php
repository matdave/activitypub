<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Model\Report;

class SubmitReport extends SelfService
{
    public function process()
    {
        $actor = $this->ownActorId();
        $subject = $this->getProperty('subject');
        $target = $this->getProperty('target', '');
        $reason = $this->getProperty('reason');
        if ($actor === null || array_key_exists('inbound', $this->properties)
            || !Input::remoteUri($this->modx, $subject)
            || ($target !== '' && !Input::remoteUri($this->modx, $target))
            || !Input::reason($reason)
        ) {
            return $this->failure('Invalid report.');
        }
        $report = $this->modx->newObject(Report::class);
        if (!$report) {
            return $this->failure('Unable to save report.');
        }
        $report->fromArray([
            'actor' => $actor,
            'inbound' => null,
            'subject' => $subject,
            'target' => $target,
            'reason' => trim($reason),
            'status' => 'open',
            'createdon' => time(),
        ]);
        if (!$report->save()) {
            return $this->failure('Unable to save report.');
        }
        return $this->success('', ['id' => (int)$report->get('id'), 'status' => 'open']);
    }
}