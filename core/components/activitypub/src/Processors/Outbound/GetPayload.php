<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\GetProcessor;

/**
 * The exact stored delivery bytes of one outbound record, for the manager's
 * "View payload" viewer. The grid rows stay redacted; the Undo rebuilds its
 * embed from these same bytes server-side.
 */
class GetPayload extends GetProcessor
{
    public $classKey = Outbound::class;
    public string $alias = 'Outbound';
    public $languageTopics = ['activitypub'];
    // objectType only names the error strings: reuse the existing
    // activitypub.remote_err_ns / _err_nfs of the Remote tab
    public $objectType = 'activitypub.remote';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::VIEW_OUTBOUND);
    }

    public function cleanup()
    {
        // own mode reads only the caller's own rows
        $scope = Permissions::ownOutboundScope($this->modx, $this->getProperty('own'));
        if ($scope !== null && ($scope <= 0 || (int)$this->object->get('actor') !== $scope)) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_nfs'));
        }

        $row = $this->object->toArray();
        $payload = (string)($row['payload'] ?? '');
        unset($row['payload']);

        // every stored row carries its delivery bytes; an empty column says so
        if (trim($payload) === '') {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_payload_missing'));
        }

        $decoded = json_decode($payload, true);

        return $this->success('', array_merge($row, [
            'payload_json' => is_array($decoded) ? $decoded : null,
            'payload_raw' => $payload,
            'payload_valid' => is_array($decoded),
        ]));
    }
}
