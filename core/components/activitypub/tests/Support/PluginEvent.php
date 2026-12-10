<?php

namespace MatDave\ActivityPub\Tests\Support;

/**
 * Runs the shipped publish/webfinger plugin element against the fake modX:
 * the include sees $modx and $scriptProperties in this scope, exactly like a
 * MODX event invocation.
 */
final class PluginEvent
{
    public const PLUGIN_PATH = __DIR__ . '/../../elements/plugins/ActivityPub.php';

    public static function run(FakeModx $modx, array $scriptProperties = [])
    {
        return include self::PLUGIN_PATH;
    }
}
