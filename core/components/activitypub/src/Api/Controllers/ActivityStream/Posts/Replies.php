<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

/**
 * The replies of a local post: the inbound Create activities that answer it.
 * A reply names the post it answers in its inReplyTo, so the resolved target
 * (resource or status) of the row identifies the post it belongs to; the
 * shared PostCollection filter already applies that rule.
 */
class Replies extends PostCollection
{
    protected const COLLECTION = 'replies';

    protected const TYPE = 'Create';
}
