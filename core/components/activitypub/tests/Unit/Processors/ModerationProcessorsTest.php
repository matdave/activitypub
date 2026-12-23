<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Mute as MuteModel;
use MatDave\ActivityPub\Model\Report;
use MatDave\ActivityPub\Processors\Moderation\GetReports;
use MatDave\ActivityPub\Processors\Moderation\Mute;
use MatDave\ActivityPub\Processors\Moderation\ReviewReport;
use MatDave\ActivityPub\Processors\Moderation\SubmitReport;
use MatDave\ActivityPub\Processors\Moderation\Unmute;
use MatDave\ActivityPub\Tests\Support\CompiledSql;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\ArrayRow;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

final class ModerationModx extends ConditionModx
{
    public array $mutes = [];
    public array $reports = [];

    public function __construct()
    {
        parent::__construct(['site_url' => 'https://local.example/']);
        $this->fakeFactories[MuteModel::class] = function (array $fields) {
            $row = new ModerationMuteRow($fields);
            $row->modx = $this;
            return $row;
        };
        $this->fakeFactories[Report::class] = function (array $fields) {
            $row = new ModerationReportRow($fields);
            $row->modx = $this;
            return $row;
        };
    }

    public function rowsFor(string $className): array
    {
        return match ($className) {
            MuteModel::class => $this->mutes,
            Report::class => $this->reports,
            default => parent::rowsFor($className),
        };
    }

    protected function matchesCriteria(mixed $row, mixed $criteria): bool
    {
        if ($row instanceof MuteModel && is_array($criteria) && isset($criteria['remote'])) {
            if (strcasecmp($row->get('remote'), $criteria['remote']) !== 0) {
                return false;
            }
            unset($criteria['remote']);
        }
        return parent::matchesCriteria($row, $criteria);
    }
}

final class ModerationMuteRow extends MuteModel
{
    use ArrayRow;

    protected function defaults(): array { return ['id' => null, 'actor' => 0, 'remote' => '', 'createdon' => 0]; }
    protected function &store(): array { return $this->modx->mutes; }
    protected function idBase(): int { return 100; }
}

final class ModerationReportRow extends Report
{
    use ArrayRow;

    protected function defaults(): array { return ['id' => null, 'actor' => 0, 'inbound' => null, 'subject' => '', 'target' => '', 'reason' => '', 'status' => 'open', 'createdon' => 0]; }
    protected function &store(): array { return $this->modx->reports; }
    protected function idBase(): int { return 200; }
}

final class ModerationProcessorsTest extends TestCase
{
    private const REMOTE = 'https://remote.example/users/alice';

    private function env(): ModerationModx
    {
        $modx = new ModerationModx();
        $modx->user = Seeds::user(1, 'alice');
        $modx->permissions = array_fill_keys(Permissions::all(), false);
        $modx->permissions[Permissions::ACCOUNT] = true;
        foreach ([1, 2] as $id) {
            $actor = new FakeActor(['id' => $id, 'user' => $id]);
            $actor->modx = $modx;
            $modx->actors[] = $actor;
        }
        return $modx;
    }

    private function runProcessor(ModerationModx $modx, string $class, array $properties = []): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $properties)->run()->response;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    public function test_mutes_are_owned_idempotent_and_isolated(): void
    {
        $modx = $this->env();
        $props = ['remote' => self::REMOTE];
        self::assertTrue($this->runProcessor($modx, Mute::class, $props)['success']);
        self::assertTrue($this->runProcessor($modx, Mute::class, $props)['success']);
        self::assertCount(1, $modx->mutes);
        self::assertSame(1, $modx->mutes[0]->get('actor'));
        $modx->user = Seeds::user(2, 'bob');
        self::assertTrue($this->runProcessor($modx, Mute::class, $props)['success']);
        $modx->user = Seeds::user(1, 'alice');
        self::assertTrue($this->runProcessor($modx, Unmute::class, $props)['success']);
        self::assertTrue($this->runProcessor($modx, Unmute::class, $props)['success']);
        self::assertCount(1, $modx->mutes);
        self::assertSame(2, array_values($modx->mutes)[0]->get('actor'));
    }

    public function test_case_sensitive_uris_and_duplicate_mutes_are_handled_independently(): void
    {
        $modx = $this->env();
        $other = 'https://remote.example/users/Alice';
        self::assertTrue($this->runProcessor($modx, Mute::class, ['remote' => self::REMOTE])['success']);
        self::assertTrue($this->runProcessor($modx, Mute::class, ['remote' => $other])['success']);
        $duplicate = new ModerationMuteRow(['id' => 999, 'actor' => 1, 'remote' => self::REMOTE]);
        $duplicate->modx = $modx;
        $modx->mutes[] = $duplicate;
        self::assertTrue($this->runProcessor($modx, Unmute::class, ['remote' => self::REMOTE])['success']);
        self::assertCount(1, $modx->mutes);
        self::assertSame($other, array_values($modx->mutes)[0]->get('remote'));
    }

    public function test_self_service_permissions_missing_actor_and_forged_ownership_are_rejected(): void
    {
        $modx = $this->env();
        foreach ([Mute::class => ['remote' => self::REMOTE], SubmitReport::class => ['subject' => self::REMOTE, 'reason' => 'abuse']] as $class => $props) {
            self::assertFalse($this->runProcessor($modx, $class, $props + ['actor' => 2])['success']);
            $modx->permissions[Permissions::ACCOUNT] = false;
            self::assertFalse($this->runProcessor($modx, $class, $props)['success']);
            $modx->permissions[Permissions::ACCOUNT] = true;
            $modx->user = Seeds::user(3, 'no-actor');
            self::assertFalse($this->runProcessor($modx, $class, $props)['success']);
            $modx->user = Seeds::user(1, 'alice');
        }
        self::assertCount(0, $modx->mutes);
        self::assertCount(0, $modx->reports);
    }

    public function test_anonymous_users_are_rejected_even_with_permissions(): void
    {
        $modx = $this->env();
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        $modx->user = null;
        foreach ([Mute::class, Unmute::class, SubmitReport::class, GetReports::class, ReviewReport::class] as $class) {
            self::assertFalse($this->runProcessor($modx, $class)['success']);
        }
    }

    public function test_failed_saves_are_reported(): void
    {
        $modx = $this->env();
        $modx->decorateRow = static function ($row): void {
            $row->saveFailsWhen = static fn () => true;
        };
        self::assertFalse($this->runProcessor($modx, Mute::class, ['remote' => self::REMOTE])['success']);
        self::assertFalse($this->runProcessor($modx, SubmitReport::class, ['subject' => self::REMOTE, 'reason' => 'abuse'])['success']);
        self::assertCount(0, $modx->mutes);
        self::assertCount(0, $modx->reports);
    }

    public function test_invalid_remote_uris_and_report_inputs_do_not_write(): void
    {
        $modx = $this->env();
        foreach (['javascript:alert(1)', 'https://user@remote.example/a', 'https://127.0.0.1/a', 'https://0x7f.0.0.1/a', 'https://localhost/a', 'https://local.example/a', 'https://remote.example/a%0d%0aevil', 'https://remote.example/\\evil', str_repeat('a', 2050), ['bad']] as $uri) {
            self::assertFalse($this->runProcessor($modx, Mute::class, ['remote' => $uri])['success']);
            self::assertFalse($this->runProcessor($modx, SubmitReport::class, ['subject' => $uri, 'reason' => 'abuse'])['success']);
        }
        foreach ([['reason' => ''], ['reason' => str_repeat('a', 4001)], ['target' => 'file:///etc/passwd'], ['inbound' => 1], ['reason' => ['bad']]] as $extra) {
            self::assertFalse($this->runProcessor($modx, SubmitReport::class, $extra + ['subject' => self::REMOTE, 'reason' => 'abuse'])['success']);
        }
        self::assertCount(0, $modx->mutes);
        self::assertCount(0, $modx->reports);
    }

    public function test_reports_require_moderation_permission_and_support_review_and_filtering(): void
    {
        $modx = $this->env();
        $result = $this->runProcessor($modx, SubmitReport::class, ['subject' => self::REMOTE, 'target' => 'https://remote.example/posts/1', 'reason' => 'abuse']);
        self::assertTrue($result['success']);
        $id = $result['object']['id'];
        self::assertSame(1, $modx->reports[0]->get('actor'));
        self::assertSame('open', $modx->reports[0]->get('status'));
        self::assertFalse($this->runProcessor($modx, GetReports::class)['success']);
        self::assertFalse($this->runProcessor($modx, ReviewReport::class, ['id' => $id, 'status' => 'dismissed'])['success']);
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        self::assertFalse($this->runProcessor($modx, ReviewReport::class, ['id' => 999, 'status' => 'reviewed'])['success']);
        self::assertFalse($this->runProcessor($modx, ReviewReport::class, ['id' => $id, 'status' => 'invalid'])['success']);
        self::assertTrue($this->runProcessor($modx, ReviewReport::class, ['id' => $id, 'status' => 'reviewed'])['success']);
        self::assertSame('reviewed', $modx->reports[0]->get('status'));
        self::assertTrue($this->runProcessor($modx, ReviewReport::class, ['id' => $id, 'status' => 'dismissed'])['success']);
        self::assertTrue($this->runProcessor($modx, ReviewReport::class, ['id' => $id, 'status' => 'dismissed'])['success']);
        self::assertSame('dismissed', $modx->reports[0]->get('status'));
        $list = $this->runProcessor($modx, GetReports::class, ['status' => 'open']);
        self::assertSame(0, $list['total']);
        $list = $this->runProcessor($modx, GetReports::class, ['status' => 'dismissed', 'dir' => 'asc']);
        self::assertSame(1, $list['total']);
        self::assertSame($id, $list['results'][0]['id']);
        self::assertFalse($this->runProcessor($modx, GetReports::class, ['status' => 'invalid'])['success']);
        self::assertFalse($this->runProcessor($modx, GetReports::class, ['limit' => 0])['success']);
    }

    public function test_report_filter_compiles_real_sql(): void
    {
        $modx = $this->env();
        $processor = GetReports::getInstance($modx, GetReports::class, ['status' => 'open']);
        $query = CompiledSql::query(Report::class);
        $processor->prepareQueryBeforeCount($query);
        $sql = CompiledSql::render($query);
        self::assertSame([], CompiledSql::violations($sql));
        self::assertStringContainsString("`Report`.`status` = 'open'", $sql);
    }
}