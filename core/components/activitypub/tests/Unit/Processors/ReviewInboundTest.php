<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Processors\Moderation\ReviewInbound;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\InboundModeration;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

final class ReviewInboundTest extends TestCase
{
    private function env(): array
    {
        $modx = new ConditionModx();
        $modx->user = Seeds::user(1, 'moderator');
        $modx->permissions = array_fill_keys(Permissions::all(), false);
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        $row = new FakeInbound([
            'id' => 42, 'status' => 10, 'actor' => 'https://remote.example/alice',
            'type' => 'Create', 'approved' => 0, 'payload' => '{"object":{"content":"hello"}}',
        ]);
        $row->modx = $modx;
        $modx->inbounds[] = $row;
        $status = new FakeStatus(['id' => 10, 'actor' => 2]);
        $status->modx = $modx;
        $modx->statuses[] = $status;
        return [$modx, $row];
    }

    private function review(ConditionModx $modx, array $properties): array
    {
        $modx->error->reset();
        $response = ReviewInbound::getInstance($modx, ReviewInbound::class, $properties)->run()->response;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    public function test_moderator_can_approve_and_hold_without_deleting(): void
    {
        [$modx, $row] = $this->env();
        $moderation = new InboundModeration($modx);
        self::assertFalse($moderation->visible($row));
        $result = $this->review($modx, ['id' => '42', 'decision' => 'approve']);
        self::assertTrue($result['success']);
        self::assertSame(['id' => 42, 'approved' => true], $result['object']);
        self::assertTrue($moderation->visible($row));
        self::assertTrue($this->review($modx, ['id' => 42, 'decision' => 'approve'])['success']);
        $result = $this->review($modx, ['id' => 42, 'decision' => 'hold']);
        self::assertTrue($result['success']);
        self::assertSame(['id' => 42, 'approved' => false], $result['object']);
        self::assertFalse($moderation->visible($row));
        self::assertSame($row, $modx->getObject(Inbound::class, ['id' => 42]));
    }

    public function test_approval_does_not_override_mutes_or_blocked_terms(): void
    {
        [$modx, $row] = $this->env();
        $modx->config['activitypub.blocked_terms'] = 'forbidden';
        $mute = new FakeMute(['actor' => 2, 'remote' => $row->get('actor')]);
        $mute->modx = $modx;
        $modx->mutes[] = $mute;
        self::assertTrue($this->review($modx, ['id' => 42, 'decision' => 'approve'])['success']);
        self::assertFalse((new InboundModeration($modx))->visible($row));
        $modx->mutes = [];
        $row->set('payload', '{"object":{"content":"forbidden"}}');
        self::assertFalse((new InboundModeration($modx))->visible($row));
        $row->set('payload', '{"object":{"content":"hello"}}');
        self::assertTrue((new InboundModeration($modx))->visible($row));
    }

    public function test_permission_cannot_be_forged_by_account_owner_or_anonymous_user(): void
    {
        [$modx, $row] = $this->env();
        $modx->permissions[Permissions::MODERATE_INBOUND] = false;
        $modx->permissions[Permissions::ACCOUNT] = true;
        $actor = new FakeActor(['id' => 1, 'user' => 1]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $ownStatus = new FakeStatus(['id' => 11, 'actor' => 1]);
        $ownStatus->modx = $modx;
        $modx->statuses[] = $ownStatus;
        $ownRow = new FakeInbound(['id' => 43, 'status' => 11, 'approved' => 0]);
        $ownRow->modx = $modx;
        $modx->inbounds[] = $ownRow;
        self::assertFalse($this->review($modx, ['id' => 43, 'decision' => 'approve'])['success']);
        self::assertFalse($this->review($modx, ['id' => 42, 'decision' => 'approve', 'actor' => 2, 'owner' => 2])['success']);
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        $modx->user = null;
        self::assertFalse($this->review($modx, ['id' => 42, 'decision' => 'approve', 'actor' => 2])['success']);
        self::assertSame(0, $row->get('approved'));
        self::assertSame(0, $ownRow->get('approved'));
    }

    public function test_invalid_inputs_and_failed_saves_return_failure(): void
    {
        [$modx, $row] = $this->env();
        foreach ([null, 0, -1, '42x', '1e2', '999999999999999999999999', [42], 99] as $id) {
            self::assertFalse($this->review($modx, ['id' => $id, 'decision' => 'approve'])['success']);
        }
        foreach ([null, '', 'approved', 'delete', 1, true, ['approve']] as $decision) {
            self::assertFalse($this->review($modx, ['id' => 42, 'decision' => $decision])['success']);
        }
        self::assertSame(0, $row->get('approved'));
        $row->saveFailsWhen = static fn () => true;
        self::assertFalse($this->review($modx, ['id' => 42, 'decision' => 'approve'])['success']);
    }
}