<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

/**
 * The shares of a local post: the inbound Announce activities that target it.
 */
class Shares extends PostCollection
{
    protected const COLLECTION = 'shares';

    protected const TYPE = 'Announce';
}
