<?php

namespace MatDave\ActivityPub\Tests\Support;

use phpseclib3\Crypt\RSA;

/**
 * Real RSA-2048/sha256 keypairs: the signature round-trip of the suite is
 * verified, not stubbed.
 */
final class Keys
{
    /** @return array{private: string, public: string} */
    public static function generate(): array
    {
        $key = RSA::createKey(2048)->withHash('sha256');
        return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
    }
}
