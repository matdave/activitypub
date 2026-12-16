<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Utils\SecretBox;
use MODX\Revolution\modX;
use phpseclib3\Crypt\AES;
use PHPUnit\Framework\TestCase;

/**
 * The credential envelope: authenticated, versioned, and fail-closed. A
 * missing or malformed key must never let a token through in the clear, and
 * every unreadable envelope returns null instead of throwing.
 */
final class SecretBoxTest extends TestCase
{
    private static function modx(?string $key = null): FakeModx
    {
        return new FakeModx($key === null ? [] : [SecretBox::SETTING_KEY => $key]);
    }

    private static function key(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function test_a_token_round_trips(): void
    {
        $box = new SecretBox(self::modx(self::key()));

        $sealed = $box->encrypt('mastodon-token-123');
        self::assertIsString($sealed);
        self::assertSame('mastodon-token-123', $box->decrypt($sealed));
    }

    public function test_the_envelope_is_versioned_and_authenticated(): void
    {
        $sealed = (new SecretBox(self::modx(self::key())))->encrypt('token');

        self::assertIsString($sealed);
        $parts = explode(':', $sealed);
        self::assertSame(SecretBox::VERSION, $parts[0]);
        self::assertSame(SecretBox::CIPHER_SODIUM, $parts[1]);
        self::assertCount(4, $parts);
        self::assertNotSame('', base64_decode($parts[2], true));
        self::assertNotSame('', base64_decode($parts[3], true));
    }

    public function test_the_plaintext_never_appears_in_the_envelope(): void
    {
        $sealed = (new SecretBox(self::modx(self::key())))->encrypt('mastodon-token-123');

        self::assertIsString($sealed);
        self::assertStringNotContainsString('mastodon-token-123', $sealed);
    }

    public function test_every_encryption_uses_a_fresh_nonce(): void
    {
        $box = new SecretBox(self::modx(self::key()));

        self::assertNotSame($box->encrypt('token'), $box->encrypt('token'));
    }

    public function test_a_different_key_cannot_decrypt(): void
    {
        $sealed = (new SecretBox(self::modx(self::key())))->encrypt('token');

        self::assertSame(null, (new SecretBox(self::modx(self::key())))->decrypt($sealed));
    }

    public function test_a_tampered_ciphertext_is_rejected(): void
    {
        $box = new SecretBox(self::modx(self::key()));
        $sealed = (string)$box->encrypt('token');
        $parts = explode(':', $sealed);
        $ciphertext = (string)base64_decode($parts[3], true);
        $ciphertext[0] = chr(ord($ciphertext[0]) ^ 0x01);
        $parts[3] = base64_encode($ciphertext);

        self::assertNull($box->decrypt(implode(':', $parts)));
    }

    public function test_a_missing_key_refuses_to_encrypt_and_warns(): void
    {
        $modx = self::modx();

        self::assertNull((new SecretBox($modx))->encrypt('token'));
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, SecretBox::SETTING_KEY));
        self::assertStringNotContainsString('token', implode("\n", $modx->messages()));
    }

    public function test_a_blank_key_refuses_to_encrypt(): void
    {
        self::assertNull((new SecretBox(self::modx('')))->encrypt('token'));
    }

    public function test_a_key_of_the_wrong_length_is_refused(): void
    {
        $modx = self::modx(base64_encode(random_bytes(16)));

        self::assertNull((new SecretBox($modx))->encrypt('token'));
        self::assertGreaterThanOrEqual(1, $modx->logCount(modX::LOG_LEVEL_WARN, SecretBox::SETTING_KEY));
    }

    public function test_a_missing_key_decrypts_to_null(): void
    {
        self::assertNull((new SecretBox(self::modx()))->decrypt('v1:x:y:z'));
    }

    public function test_garbage_and_unknown_versions_return_null(): void
    {
        $box = new SecretBox(self::modx(self::key()));

        foreach (['', 'garbage', 'v1', 'v2:sodium:abc:def', 'v1:sodium:!!!:!!!', 'v1:unknown:abc:def', 'v1:aes-256-gcm:abc:def'] as $garbage) {
            self::assertNull($box->decrypt($garbage), $garbage);
        }
    }

    /**
     * The AES-GCM fallback is what a host without sodium reads. Encrypt on a
     * sodium host always uses sodium, so the fallback format is pinned by
     * building the envelope with phpseclib directly against the same key.
     */
    public function test_an_aes_gcm_envelope_decrypts(): void
    {
        $key = self::key();
        $raw = (string)base64_decode($key, true);
        $nonce = random_bytes(12);
        $aes = new AES('gcm');
        $aes->setKey($raw);
        $aes->setNonce($nonce);
        $ciphertext = $aes->encrypt('fallback-token');
        $sealed = implode(':', [
            SecretBox::VERSION,
            SecretBox::CIPHER_AES,
            base64_encode($nonce),
            base64_encode($ciphertext),
            base64_encode($aes->getTag()),
        ]);

        self::assertSame('fallback-token', (new SecretBox(self::modx($key)))->decrypt($sealed));
        self::assertNull((new SecretBox(self::modx(self::key())))->decrypt($sealed));
    }

    public function test_has_key_reports_usability(): void
    {
        self::assertTrue((new SecretBox(self::modx(self::key())))->hasKey());
        self::assertFalse((new SecretBox(self::modx()))->hasKey());
        self::assertFalse((new SecretBox(self::modx('not-base64!')))->hasKey());
    }
}
