<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid;

/**
 * Runs the real manager processors over the fake modX, the same path the
 * manager UI takes.
 */
final class Processors
{
    /**
     * Run the grid update processor with a JSON data payload and return its
     * response array ($response['success'], the row object under 'object').
     */
    public static function runGrid(FakeModx $modx, array $data, string $class = UpdateFromGrid::class): array
    {
        $modx->error->reset();
        return $class::getInstance($modx, $class, ['data' => json_encode($data)])->run()->response;
    }
}
