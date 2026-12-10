<?php

namespace MatDave\ActivityPub\Processors\Inbound;

use MatDave\ActivityPub\Model\Inbound;
use MODX\Revolution\Processors\Model\GetProcessor;

/**
 * The raw payload of one inbound activity, for the manager's "View payload"
 * viewer. The grid rows stay redacted; this single-row read serves the
 * stored bytes as received.
 */
class GetPayload extends GetProcessor
{
    public $classKey = Inbound::class;
    public string $alias = 'Inbound';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.inbound';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function cleanup()
    {
        $row = $this->object->toArray();
        $payload = (string)($row['payload'] ?? '');
        unset($row['payload']);

        // empty payloads are not an error of the viewer: say so, one lexicon key
        if (trim($payload) === '') {
            return $this->failure($this->modx->lexicon('activitypub.inbound_err_payload_missing'));
        }

        // rows older than the validator may carry broken JSON: the raw
        // string still goes out, the flag tells the window to show it verbatim
        $decoded = json_decode($payload, true);

        return $this->success('', array_merge($row, [
            'payload_json' => is_array($decoded) ? $decoded : null,
            'payload_raw' => $payload,
            'payload_valid' => is_array($decoded),
        ]));
    }
}
