<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Utils\Delivery;

/**
 * Delivery seam double: records the deliveries, the inbox POSTs and the
 * remote fetches of a run, answering success without any HTTP.
 */
class RecordingDelivery extends Delivery
{
    public FakeModx $fake;
    /** @var array<array{activity: int, actor: int, resource: int}> */
    public array $deliveries = [];
    /** @var array<array{inbox: string, doc: array, actor: int}> */
    public array $inboxPosts = [];
    /** @var string[] */
    public array $fetched = [];

    public function __construct(FakeModx $modx)
    {
        parent::__construct($modx);
        $this->fake = $modx;
    }

    public function deliver(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        $this->deliveries[] = [
            'activity' => $activity->get('id'),
            'actor' => $actor->get('id'),
            'resource' => $activity->get('resource'),
        ];
        return [];
    }

    public function fetchActor(string $url, ?Actor $signer = null): ?array
    {
        $this->fetched[] = $url;
        return null;
    }

    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array
    {
        $this->inboxPosts[] = ['inbox' => $inbox, 'doc' => $doc, 'actor' => $actor->get('id')];
        return ['ok' => true, 'status' => 202, 'error' => null];
    }
}
