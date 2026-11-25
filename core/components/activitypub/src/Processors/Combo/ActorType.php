<?php

namespace MatDave\ActivityPub\Processors\Combo;

use MatDave\ActivityPub\Service;
use MODX\Revolution\Processors\Processor;

class ActorType extends Processor
{
    public function getLanguageTopics()
    {
        return ['activitypub:default'];
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function process()
    {
        $availableTypes = Service::ACTOR_TYPES;
        
        $query = $this->getProperty('query');
        if (!empty($query)) {
            $availableTypes = array_filter($availableTypes, function ($directive) use ($query) {
                return stripos($directive, $query) !== false;
            });
        }
        $start = $this->getProperty('start', 0);
        $limit = $this->getProperty('limit', 0);
        $total = count($availableTypes);
        if ($limit > 0) {
            $availableTypes = array_slice($availableTypes, $start, $limit);
        }
        $typeFormat = [];

        foreach ($availableTypes as $directive) {
            $typeFormat[] = [
                'value' => $directive,
            ];
        }

        return $this->outputArray(array_values($typeFormat), $total);
    }
}