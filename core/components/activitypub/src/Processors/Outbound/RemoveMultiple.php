<?php

namespace MatDave\ActivityPub\Processors\Outbound;

class RemoveMultiple extends Remove
{
    /** @var int[] */
    public array $outbounds = [];

    public function initialize()
    {
        $ids = $this->getProperty('outbounds', $this->getProperty('ids', ''));
        if (empty($ids)) {
            return $this->modx->lexicon('activitypub.remote_err_ns');
        }
        $this->outbounds = array_values(array_filter(array_map('intval', explode(',', (string)$ids))));
        if ($this->outbounds === []) {
            return $this->modx->lexicon('activitypub.remote_err_ns');
        }
        return true;
    }

    public function process()
    {
        foreach ($this->outbounds as $outbound) {
            $this->setProperty('id', $outbound);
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
