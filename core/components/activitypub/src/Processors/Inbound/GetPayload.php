<?php

namespace MatDave\ActivityPub\Processors\Inbound;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\AccountPosts;
use MatDave\ActivityPub\Utils\Permissions;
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

    /**
     * An account-only caller may only read a row about one of their own
     * posts; the resolved row is checked after the id lookup, so a forged id
     * of another actor is refused, never served.
     */
    public function initialize()
    {
        $initialized = parent::initialize();
        if ($initialized !== true) {
            return $initialized;
        }

        if ($this->ownedRow() === false) {
            $this->object = null;
            return Permissions::denied($this->modx);
        }

        return true;
    }

    /** null when the caller is not account-scoped, false when the row is foreign. */
    private function ownedRow(): ?bool
    {
        $scope = Permissions::accountScope($this->modx, Permissions::VIEW_INBOUND);
        if ($scope === null) {
            return null;
        }
        $actor = Permissions::accountActor($this->modx);
        if ($actor === null) {
            return false;
        }
        [$resourceIds, $targetUris, $statusIds] = (new AccountPosts($this->modx))->scopes($scope, (string)$actor->get('username'));

        return AccountPosts::ownsInbound($this->object, $resourceIds, $targetUris, $statusIds);
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && (Permissions::has($this->modx, Permissions::VIEW_INBOUND)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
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
