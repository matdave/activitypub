<?php

namespace MatDave\ActivityPub\Processors\Credential;

/**
 * Remove the caller's own linked account. Idempotent: unlinking an actor that
 * has no credential succeeds and changes nothing, so a double click (or a
 * retry after a dropped response) cannot fail the page.
 */
class Unlink extends Base
{
    public function process()
    {
        $actor = $this->ownActor();
        if (!$actor) {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_no_actor'));
        }
        if ($this->foreignActorRequested($actor)) {
            return $this->failure($this->modx->lexicon('permission_denied_processor'));
        }

        $credential = $this->credential($actor);
        if ($credential !== null) {
            try {
                $removed = $credential->remove();
            } catch (\Throwable) {
                $removed = false;
            }
            if (!$removed) {
                return $this->failure($this->modx->lexicon('activitypub.credential.err_save'));
            }
        }

        return $this->success('', self::summary(null));
    }
}
