<?php

namespace MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts;

/**
 * The replies of a local post: the inbound Create activities that answer it.
 */
class Replies extends PostCollection
{
    protected const COLLECTION = 'replies';

    protected const TYPE = 'Create';

    /**
     * A reply names the post it answers in its inReplyTo, so the resolved
     * resource of the row identifies the post it belongs to.
     *
     * @param \xPDO\xPDOQuery $c
     */
    protected function filter($c, string $postUri, int $resourceId): void
    {
        // the nested group keeps the OR inside the parentheses
        $c->where([
            'type' => static::TYPE,
            ['resource' => $resourceId, 'OR:target:=' => $postUri],
        ]);
    }
}
