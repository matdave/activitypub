<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modX;
use phpseclib3\Crypt\AES;
use Throwable;

/**
 * Authenticated encryption for stored third-party credentials.
 *
 * The key is the generated `activitypub.secret_key` system setting: 32 random
 * bytes, base64-encoded. It is created by the package install script and is
 * deliberately never a declared setting with a default, so a package upgrade
 * cannot overwrite it.
 *
 * Envelope (self-describing, versioned):
 *
 *   v1:<cipher>:<base64 nonce>:<base64 ciphertext>[:<base64 tag>]
 *
 * `cipher` is `xsalsa20poly1305` (sodium_crypto_secretbox, preferred) or
 * `aes-256-gcm` (phpseclib, used when sodium is unavailable); only the GCM
 * form carries the trailing authentication tag. Any malformed, tampered or
 * undecryptable value returns null, never an exception, and the plaintext is
 * never logged.
 */
final class SecretBox
{
    public const SETTING_KEY = 'activitypub.secret_key';

    public const VERSION = 'v1';

    public const CIPHER_SODIUM = 'xsalsa20poly1305';

    public const CIPHER_AES = 'aes-256-gcm';

    private const KEY_BYTES = 32;

    private const SODIUM_NONCE_BYTES = 24;

    private const AES_NONCE_BYTES = 12;

    private ?modX $modx;

    public function __construct(?modX $modx = null)
    {
        $this->modx = $modx;
    }

    public function encrypt(string $plain): ?string
    {
        $key = $this->key();
        if ($key === null) {
            $this->warn('no usable ' . self::SETTING_KEY . ' setting, refusing to store the credential');
            return null;
        }

        try {
            if (function_exists('sodium_crypto_secretbox')) {
                $nonce = random_bytes(self::SODIUM_NONCE_BYTES);
                $ciphertext = sodium_crypto_secretbox($plain, $nonce, $key);

                return implode(':', [
                    self::VERSION,
                    self::CIPHER_SODIUM,
                    base64_encode($nonce),
                    base64_encode($ciphertext),
                ]);
            }

            $nonce = random_bytes(self::AES_NONCE_BYTES);
            $aes = new AES('gcm');
            $aes->setKey($key);
            $aes->setNonce($nonce);
            $ciphertext = $aes->encrypt($plain);

            return implode(':', [
                self::VERSION,
                self::CIPHER_AES,
                base64_encode($nonce),
                base64_encode($ciphertext),
                base64_encode($aes->getTag()),
            ]);
        } catch (Throwable $e) {
            $this->warn('unable to encrypt the credential: ' . $e->getMessage());
            return null;
        }
    }

    public function decrypt(?string $sealed): ?string
    {
        if (!is_string($sealed) || $sealed === '') {
            return null;
        }
        $key = $this->key();
        if ($key === null) {
            return null;
        }

        $parts = explode(':', $sealed);
        if (count($parts) < 4 || $parts[0] !== self::VERSION) {
            return null;
        }

        $cipher = $parts[1];
        $nonce = base64_decode($parts[2], true);
        $ciphertext = base64_decode($parts[3], true);
        if (!is_string($nonce) || !is_string($ciphertext) || $ciphertext === '') {
            return null;
        }

        try {
            if ($cipher === self::CIPHER_SODIUM) {
                if (!function_exists('sodium_crypto_secretbox_open')
                    || strlen($nonce) !== self::SODIUM_NONCE_BYTES
                ) {
                    return null;
                }
                $plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);

                return is_string($plain) ? $plain : null;
            }

            if ($cipher === self::CIPHER_AES) {
                if (count($parts) !== 5 || strlen($nonce) !== self::AES_NONCE_BYTES) {
                    return null;
                }
                $tag = base64_decode($parts[4], true);
                if (!is_string($tag) || $tag === '') {
                    return null;
                }
                $aes = new AES('gcm');
                $aes->setKey($key);
                $aes->setNonce($nonce);
                $aes->setTag($tag);
                $plain = $aes->decrypt($ciphertext);

                return is_string($plain) ? $plain : null;
            }
        } catch (Throwable) {
            // a tampered or unreadable envelope is invalid, not an error
            return null;
        }

        return null;
    }

    /** Is a usable key configured? The credential UI may warn when not. */
    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    private function key(): ?string
    {
        $value = $this->modx?->getOption(self::SETTING_KEY);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $key = base64_decode(trim($value), true);
        if (!is_string($key) || strlen($key) !== self::KEY_BYTES) {
            $this->warn('the ' . self::SETTING_KEY . ' setting is not 32 base64-encoded bytes');
            return null;
        }

        return $key;
    }

    private function warn(string $message): void
    {
        $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub credential: ' . $message . '.');
    }
}
