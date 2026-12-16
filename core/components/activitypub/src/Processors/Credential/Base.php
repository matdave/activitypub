<?php

namespace MatDave\ActivityPub\Processors\Credential;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Credential;
use MatDave\ActivityPub\Processors\Account\Base as AccountBase;
use Throwable;

/**
 * The shared shape of the linked-account processors.
 *
 * Like the account processors, the actor is the one owned by the logged-in
 * user. A client-supplied `actor` id is only ever compared, never trusted: a
 * request naming another actor is refused before any row is read or written.
 * The token and its ciphertext never enter a response.
 */
abstract class Base extends AccountBase
{
    public const SERVICE = 'mastodon';

    protected function ownActor(): ?Actor
    {
        return $this->actor();
    }

    /** Did the request carry an actor id that is not the caller's own? */
    protected function foreignActorRequested(Actor $actor): bool
    {
        $requested = (int)$this->getProperty('actor', 0);

        return $requested > 0 && $requested !== (int)$actor->get('id');
    }

    protected function credential(Actor $actor, string $service = self::SERVICE): ?Credential
    {
        try {
            $row = $this->modx->getObject(Credential::class, [
                'actor' => (int)$actor->get('id'),
                'service' => $service,
            ]);
        } catch (Throwable) {
            // files deployed before the package upgrade: no table yet
            return null;
        }

        return $row instanceof Credential ? $row : null;
    }

    /** @return array<string, mixed> */
    protected static function metaOf(?Credential $credential): array
    {
        if (!$credential) {
            return [];
        }
        $meta = $credential->get('meta');
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * The public summary of a credential. It carries only the stored account
     * metadata: never the secret column, never the token.
     *
     * @return array<string, mixed>
     */
    protected static function summary(?Credential $credential, string $service = self::SERVICE): array
    {
        $summary = [
            'linked' => false,
            'service' => $service,
            'instance' => '',
            'handle' => '',
            'acct' => '',
            'username' => '',
            'display_name' => '',
            'avatar' => '',
            'verifiedon' => null,
            'enabled' => false,
            'invalid' => false,
            'invalid_reason' => '',
        ];
        if (!$credential) {
            return $summary;
        }

        $meta = self::metaOf($credential);
        $summary['linked'] = true;
        $summary['instance'] = (string)($meta['instance'] ?? '');
        $summary['handle'] = self::handle($meta);
        $summary['acct'] = (string)($meta['acct'] ?? '');
        $summary['username'] = (string)($meta['username'] ?? '');
        $summary['display_name'] = (string)($meta['display_name'] ?? '');
        $summary['avatar'] = (string)($meta['avatar'] ?? '');
        $verifiedon = $credential->get('verifiedon');
        $summary['verifiedon'] = $verifiedon === null ? null : (int)$verifiedon;
        $summary['enabled'] = !empty($meta['enabled']);
        $summary['invalid'] = !empty($meta['invalid']);
        $summary['invalid_reason'] = $summary['invalid'] ? (string)($meta['invalid_reason'] ?? '') : '';

        return $summary;
    }

    /** The `acct@instance` handle the page prefixes with `@`; empty when unlinked. */
    protected static function handle(array $meta): string
    {
        $acct = ltrim((string)($meta['acct'] ?? ''), '@');
        $instance = (string)($meta['instance'] ?? '');
        if ($acct === '' || $instance === '') {
            return '';
        }
        // a remote-style acct is already fully qualified
        if (str_contains($acct, '@')) {
            return $acct;
        }

        return $acct . '@' . $instance;
    }
}
