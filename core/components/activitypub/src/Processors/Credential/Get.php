<?php

namespace MatDave\ActivityPub\Processors\Credential;

use MatDave\ActivityPub\Model\Actor;
use MODX\Revolution\modX;

/**
 * The linked-account status the page renders. It is the only read path of the
 * credential table outside the processors, and it deliberately exposes the
 * stored account metadata only: the token and the ciphertext column never
 * leave the server.
 */
class Get extends Base
{
    public function process()
    {
        $actor = $this->ownActor();
        if (!$actor) {
            return $this->success('', self::summary(null));
        }
        if ($this->foreignActorRequested($actor)) {
            return $this->failure($this->modx->lexicon('permission_denied_processor'));
        }

        return $this->success('', self::summary($this->credential($actor)));
    }

    /**
     * The summary of the caller's credential, shared by the processor and the
     * page controller so the first render needs no second request.
     *
     * @return array<string, mixed>
     */
    public static function build(modX $modx, ?Actor $actor): array
    {
        if (!$actor) {
            return self::summary(null);
        }

        try {
            $row = $modx->getObject(\MatDave\ActivityPub\Model\Credential::class, [
                'actor' => (int)$actor->get('id'),
                'service' => self::SERVICE,
            ]);
        } catch (\Throwable) {
            // files deployed before the package upgrade: no table yet
            $row = null;
        }

        return self::summary($row instanceof \MatDave\ActivityPub\Model\Credential ? $row : null);
    }
}
