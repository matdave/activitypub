<?php

namespace MatDave\ActivityPub\Processors\Activity;

class RemoveMultiple extends Remove
{
    /** @var int[] */
    public array $activities = [];

    public function initialize()
    {
        $ids = $this->getProperty('activities', $this->getProperty('ids', ''));
        if (empty($ids)) {
            return $this->modx->lexicon('activitypub.activity_err_ns');
        }
        $this->activities = array_values(array_filter(array_map('intval', explode(',', (string)$ids))));
        if ($this->activities === []) {
            return $this->modx->lexicon('activitypub.activity_err_ns');
        }
        return true;
    }

    public function process()
    {
        foreach ($this->activities as $activity) {
            $this->setProperty('id', $activity);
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
