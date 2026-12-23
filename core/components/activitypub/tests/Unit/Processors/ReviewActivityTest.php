<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Activity\Review;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The outbound review processor: gated on activitypub_moderate_outbound,
 * validates its input, and hands approve (with the reviewed hash) and
 * reject to the service.
 */
final class ReviewActivityTest extends TestCase
{
    /** @return array{0: FakeModx, 1: ReviewRecordingService} */
    private function env(bool $canModerate = true): array
    {
        $modx = Seeds::modx();
        $modx->user = Seeds::user(1, 'moderator');
        $modx->permissions = array_fill_keys(Permissions::all(), false);
        $modx->permissions[Permissions::MODERATE_OUTBOUND] = $canModerate;
        $svc = (new \ReflectionClass(ReviewRecordingService::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        return [$modx, $svc];
    }

    private function review(FakeModx $modx, array $properties): array
    {
        $modx->error->reset();
        $processor = Review::getInstance($modx, Review::class, $properties);
        $response = $processor->checkPermissions() ? $processor->run()->response : ['success' => false, 'message' => 'denied'];
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    public function test_approve_passes_the_reviewed_hash(): void
    {
        [$modx, $svc] = $this->env();

        $result = $this->review($modx, ['id' => '7', 'decision' => 'approve', 'hash' => 'abc']);

        self::assertTrue($result['success']);
        self::assertSame([['approve', 7, 'abc']], $svc->calls);
    }

    public function test_reject_and_failures_are_reported(): void
    {
        [$modx, $svc] = $this->env();
        $svc->answer = 'not_held';

        $result = $this->review($modx, ['id' => 7, 'decision' => 'reject']);

        self::assertFalse($result['success']);
        self::assertSame([['reject', 7]], $svc->calls);
    }

    public function test_invalid_input_reaches_nothing(): void
    {
        [$modx, $svc] = $this->env();

        self::assertFalse($this->review($modx, ['id' => 0, 'decision' => 'approve'])['success']);
        self::assertFalse($this->review($modx, ['id' => 7, 'decision' => 'publish'])['success']);
        self::assertSame([], $svc->calls);
    }

    public function test_the_permission_is_required(): void
    {
        [$modx, $svc] = $this->env(false);
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        $modx->permissions[Permissions::VIEW_ACTIVITY] = true;

        self::assertFalse($this->review($modx, ['id' => 7, 'decision' => 'approve', 'hash' => 'abc'])['success']);
        self::assertSame([], $svc->calls);
    }
}

final class ReviewRecordingService extends Service
{
    public array $calls = [];
    public ?string $answer = null;

    public function approveActivity(int $activityId, string $hash): ?string
    {
        $this->calls[] = ['approve', $activityId, $hash];
        return $this->answer;
    }

    public function rejectActivity(int $activityId): ?string
    {
        $this->calls[] = ['reject', $activityId];
        return $this->answer;
    }
}
