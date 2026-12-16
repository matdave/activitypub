<?php

namespace MatDave\ActivityPub\Processors\Credential;

use MatDave\ActivityPub\Model\Credential;
use MatDave\ActivityPub\Utils\MastodonClient;
use MatDave\ActivityPub\Utils\SecretBox;
use Throwable;

/**
 * Link the caller's own actor to an external Mastodon account with a pasted
 * access token. The token is verified against the instance before anything is
 * stored, then encrypted by SecretBox; the plaintext token is never persisted,
 * logged or returned. A failed verification stores nothing, and a re-link
 * replaces the single (actor, service) row while keeping its enabled flag.
 */
class Link extends Base
{
    /** Test seam: inject a MastodonClient with a mock transport. */
    public ?MastodonClient $client = null;

    public function process()
    {
        $actor = $this->ownActor();
        if (!$actor) {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_no_actor'));
        }
        if ($this->foreignActorRequested($actor)) {
            return $this->failure($this->modx->lexicon('permission_denied_processor'));
        }

        $instance = (string)$this->getProperty('instance');
        $token = trim((string)$this->getProperty('token'));
        if ($token === '') {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_token'));
        }

        $normalized = MastodonClient::normalizeInstance($instance);
        if ($normalized['host'] === null) {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_instance'));
        }

        $result = $this->client()->verifyCredentials($normalized['host'], $token);
        if (!$result['ok']) {
            return $this->classifiedFailure($result);
        }

        $sealed = (new SecretBox($this->modx))->encrypt($token);
        if ($sealed === null) {
            // never fall back to storing the plaintext token
            return $this->failure($this->modx->lexicon('activitypub.credential.err_key'));
        }

        $account = $result['account'] ?? [];
        $existing = $this->credential($actor);
        $meta = [
            'instance' => $normalized['host'],
            'account_id' => (string)($account['id'] ?? ''),
            'acct' => (string)($account['acct'] ?? ''),
            'username' => (string)($account['username'] ?? ''),
            'display_name' => (string)($account['display_name'] ?? ''),
            'avatar' => (string)($account['avatar'] ?? ''),
            'enabled' => $existing ? !empty(self::metaOf($existing)['enabled']) : true,
        ];
        $now = time();

        try {
            $credential = $existing ?? $this->modx->newObject(Credential::class);
            if (!$credential instanceof Credential) {
                return $this->failure($this->modx->lexicon('activitypub.credential.err_save'));
            }
            $credential->set('actor', (int)$actor->get('id'));
            $credential->set('service', self::SERVICE);
            $credential->set('secret', $sealed);
            $credential->set('meta', (string)json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $credential->set('verifiedon', $now);
            if (!$existing) {
                $credential->set('createdon', $now);
            }
            if (!$credential->save()) {
                return $this->failure($this->modx->lexicon('activitypub.credential.err_save'));
            }
        } catch (Throwable) {
            // the exception text can carry SQL, never the token; log no details
            $this->modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_WARN,
                'ActivityPub credential: the linked account could not be saved.'
            );
            return $this->failure($this->modx->lexicon('activitypub.credential.err_save'));
        }

        return $this->success('', self::summary($credential));
    }

    private function client(): MastodonClient
    {
        return $this->client ??= new MastodonClient($this->modx);
    }

    /** @param array{error: ?string, retry_after: ?int} $result */
    private function classifiedFailure(array $result)
    {
        $error = (string)($result['error'] ?? MastodonClient::ERROR_UNREACHABLE);
        $lexicon = match ($error) {
            MastodonClient::ERROR_INVALID_INSTANCE => 'activitypub.credential.err_instance',
            MastodonClient::ERROR_UNAUTHORIZED => 'activitypub.credential.err_unauthorized',
            MastodonClient::ERROR_RATE_LIMITED => 'activitypub.credential.err_rate_limited',
            MastodonClient::ERROR_SERVER_ERROR => 'activitypub.credential.err_server',
            MastodonClient::ERROR_INVALID_RESPONSE => 'activitypub.credential.err_response',
            default => 'activitypub.credential.err_unreachable',
        };

        return $this->failure(
            $this->modx->lexicon($lexicon, ['retry_after' => (string)($result['retry_after'] ?? '')]),
            [
                'error' => $error,
                'retry_after' => $result['retry_after'] ?? null,
            ]
        );
    }
}
