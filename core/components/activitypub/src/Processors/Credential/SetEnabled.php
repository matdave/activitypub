<?php

namespace MatDave\ActivityPub\Processors\Credential;

/**
 * Toggle the cross-post flag of the caller's linked account. Cross-posting
 * itself is not implemented yet; this stores the owner's intent in the meta
 * document for the later publishing path.
 */
class SetEnabled extends Base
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
        if ($credential === null) {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_not_linked'));
        }

        $meta = self::metaOf($credential);
        $meta['enabled'] = filter_var($this->getProperty('enabled', false), FILTER_VALIDATE_BOOLEAN);
        $credential->set('meta', (string)json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        try {
            $saved = $credential->save();
        } catch (\Throwable) {
            $saved = false;
        }
        if (!$saved) {
            return $this->failure($this->modx->lexicon('activitypub.credential.err_save'));
        }

        return $this->success('', self::summary($credential));
    }
}
