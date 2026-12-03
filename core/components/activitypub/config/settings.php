<?php

declare(strict_types=1);

use Monolog\Logger;
use MatDave\ActivityPub\Service;

return static function (string $appEnv) {
    $settings = [
        'app_env' => $appEnv,
        'di_compilation_path' => __DIR__ . '/../var/compiled',
        'display_error_details' => false,
        'log_errors' => true,
        'base_path_app' => '',
        // The Slim app boots before MODX, so it cannot read the
        // activitypub.base_path system setting; it mirrors that setting via
        // ACTIVITYPUB_BASE_PATH (or base_path_manage in local.php). This
        // mirror exists ONLY for the route table boot ($app->setBasePath in
        // public/index.php): every actor URI, keyId and inbox owner
        // derivation after the modX initialize comes from the one formula in
        // Service::ownerUriFor(). Keep the values in sync.
        'base_path_manage' => Service::normalizeBasePath(
            $_ENV['ACTIVITYPUB_BASE_PATH'] ?? $_SERVER['ACTIVITYPUB_BASE_PATH'] ?? null
        ),
        'logger' => [
            'name' => 'api',
            'path' => dirname(__FILE__, 2) . '/var/log/app.log',
            'level' => Logger::ERROR
        ],
    ];

    if (is_readable(__DIR__ . '/local.php')) {
        $localSettings = require __DIR__ . '/local.php';
        $settings = array_merge($settings, $localSettings);
    }
    // a local.php override is normalized like the setting too
    $settings['base_path_manage'] = Service::normalizeBasePath($settings['base_path_manage']);

    if ($settings['app_env'] === 'DEVELOPMENT' || $settings['app_env'] === 'TEST') {
        $settings['di_compilation_path'] = '';
        $settings['display_error_details'] = true;
        $settings['logger']['level'] = Logger::DEBUG;
    }

    return $settings;
};
