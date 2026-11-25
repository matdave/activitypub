<?php

namespace MatDave\ActivityPub\Processors\Follower;

class RemoveMultiple extends Remove
{
    /** @var int[] */
    public array $followers = [];

    public function initialize()
    {
        $ids = $this->getProperty('followers', $this->getProperty('ids', ''));
        if (empty($ids)) {
            return $this->modx->lexicon('activitypub.follower_err_ns');
        }
        $this->followers = array_values(array_filter(array_map('intval', explode(',', (string)$ids))));
        if ($this->followers === []) {
            return $this->modx->lexicon('activitypub.follower_err_ns');
        }
        return true;
    }

    public function process()
    {
        foreach ($this->followers as $follower) {
            $this->setProperty('id', $follower);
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
