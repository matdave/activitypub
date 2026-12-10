<?php

namespace MatDave\ActivityPub\Tests\Support;

use MODX\Revolution\modX;

/**
 * The thinnest modX double: only the option map, for the code paths that
 * never touch services, events or storage (the manager controller resolution
 * of the ControllerResolutionTest).
 */
class BareModx extends modX
{
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false)
    {
        if ($options !== null && array_key_exists($key, $options)) {
            return $options[$key];
        }
        return $this->config[$key] ?? $default;
    }
}
