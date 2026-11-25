<?php

namespace MatDave\ActivityPub\Processors\Actor;

class RemoveMultiple extends Remove
{
    /** @var int[] */
    public array $actors = [];

    public function initialize()
    {
        $ids = $this->getProperty('actors', $this->getProperty('ids', ''));
        if (empty($ids)) {
            return $this->modx->lexicon('activitypub.actor_err_ns');
        }
        $this->actors = array_values(array_filter(array_map('intval', explode(',', (string)$ids))));
        if ($this->actors === []) {
            return $this->modx->lexicon('activitypub.actor_err_ns');
        }
        return true;
    }

    public function process()
    {
        foreach ($this->actors as $actor) {
            $this->setProperty('id', $actor);
            $initialized = parent::initialize();
            if ($initialized === true) {
                $o = parent::process();
                if (!$o['success']) {
                    return $o;
                }
            } else {
                return $this->failure($initialized);
            }
        }

        return $this->success();
    }
}
