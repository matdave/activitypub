<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

/**
 * The likes of a local post: the inbound Like activities that target it.
 */
class Likes extends PostCollection
{
    protected const COLLECTION = 'likes';

    protected const TYPE = 'Like';
}
