<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Utils\Delivery;

/**
 * The delivery seam double: records the batch deliveries, the remote fetches
 * and the inbox posts of a run without touching the network. Injected
 * through Service::setDelivery() / Delivery's client seam.
 *
 * The one delivery double of the suite (the recording double of the
 * publish-plugin and backfill harnesses merged with the parameterized seam);
 * $nextFetch / $nextInboxResult parameterize what the remote answers.
 */
class SeamDelivery extends Delivery
{
    /** every deliver() call as [activity, actor, resource], in order */
    public array $deliveries = [];

    /** every fetchActor() url, in order */
    public array $fetched = [];

    /** every deliverToInbox() call as [inbox, doc, actor], in order */
    public array $inboxPosts = [];

    /** the document the next fetchActor() returns */
    public ?array $nextFetch = null;

    public array $nextInboxResult = ['ok' => true, 'status' => 202, 'error' => null];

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
        return $this->nextFetch;
    }

    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array
    {
        $this->inboxPosts[] = ['inbox' => $inbox, 'doc' => $doc, 'actor' => $actor->get('id')];
        return $this->nextInboxResult;
    }

    public function deliverToInboxFor(string $inbox, string $recipient, array $doc, Actor $actor): array
    {
        return $this->deliverToInbox($inbox, $doc, $actor);
    }
}
