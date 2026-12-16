<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Processors\Actor\GetList as ActorGetList;
use MatDave\ActivityPub\Processors\Credential\Get as CredentialGet;
use MatDave\ActivityPub\Tests\Support\CompiledSql;
use MatDave\ActivityPub\Tests\Support\CompilingModx;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCredential;
use MatDave\ActivityPub\Tests\Support\Seeds;
use PHPUnit\Framework\TestCase;

/**
 * The credential table is deliberately outside every existing read path: the
 * actor grid neither joins nor selects it, no processor outside
 * Processors/Credential mentions it, and the linked-account summary has a
 * fixed shape that carries no secret column or token.
 */
final class CredentialExposureTest extends TestCase
{
    public function test_the_actor_grid_does_not_select_the_credential_table(): void
    {
        $modx = new CompilingModx(['site_url' => Seeds::SITE_URL]);
        $query = CompiledSql::query(Actor::class);
        ActorGetList::getInstance($modx, ActorGetList::class, [])->prepareQueryBeforeCount($query);
        $sql = CompiledSql::render($query);

        self::assertStringNotContainsString('ap_credential', $sql);
        self::assertStringNotContainsString('secret', $sql);
    }

    public function test_the_actor_grid_row_has_no_credential_columns(): void
    {
        $modx = new ConditionModx();
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'alice', 'type' => 'Person']);
        $actor->modx = $modx;

        $processor = ActorGetList::getInstance($modx, ActorGetList::class, []);
        $row = $processor->prepareRow($actor);

        foreach (['secret', 'credential', 'credentials', 'meta'] as $key) {
            self::assertArrayNotHasKey($key, $row, $key);
        }
    }

    public function test_no_processor_outside_the_credential_package_reads_the_table(): void
    {
        $root = dirname(__DIR__, 3) . '/src/Processors';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        $scanned = 0;
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (str_contains(str_replace('\\', '/', $path), '/Processors/Credential/')) {
                continue;
            }
            $scanned++;
            $source = (string)file_get_contents($path);
            self::assertStringNotContainsString('ap_credential', $source, $path);
            self::assertStringNotContainsString('Model\\Credential', $source, $path);
        }
        self::assertGreaterThan(0, $scanned, 'the processor scan found no files');
    }

    public function test_the_linked_account_summary_has_no_secret_fields(): void
    {
        $modx = new ConditionModx();
        $actor = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;

        $credential = new FakeCredential([
            'actor' => 1,
            'service' => 'mastodon',
            'secret' => 'v1:sodium:nonce:ciphertext',
            'meta' => json_encode([
                'instance' => 'mastodon.social',
                'account_id' => '42',
                'acct' => 'alice',
                'username' => 'alice',
                'display_name' => 'Alice',
                'avatar' => '',
                'enabled' => true,
            ]),
            'verifiedon' => 1000,
            'createdon' => 500,
        ]);
        $credential->modx = $modx;
        $modx->credentials[] = $credential;

        $summary = CredentialGet::build($modx, $actor);

        self::assertSame(
            ['acct', 'avatar', 'display_name', 'enabled', 'handle', 'instance', 'invalid', 'invalid_reason', 'linked', 'service', 'username', 'verifiedon'],
            $this->sortedKeys($summary)
        );
        self::assertStringNotContainsString('ciphertext', (string)json_encode($summary));
    }

    /** @return string[] */
    private function sortedKeys(array $summary): array
    {
        $keys = array_keys($summary);
        sort($keys);

        return $keys;
    }
}
