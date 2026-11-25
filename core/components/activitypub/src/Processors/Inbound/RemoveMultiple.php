<?php

namespace MatDave\ActivityPub\Processors\Inbound;

class RemoveMultiple extends Remove
{
    /** @var int[] */
    public array $inbounds = [];

    public function initialize()
    {
        $ids = $this->getProperty('inbounds', $this->getProperty('ids', ''));
        if (empty($ids)) {
            return $this->modx->lexicon('activitypub.inbound_err_ns');
        }
        $this->inbounds = array_values(array_filter(array_map('intval', explode(',', (string)$ids))));
        if ($this->inbounds === []) {
            return $this->modx->lexicon('activitypub.inbound_err_ns');
        }
        return true;
    }

    public function process()
    {
        foreach ($this->inbounds as $inbound) {
            $this->setProperty('id', $inbound);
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
