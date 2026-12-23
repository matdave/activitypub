<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Processor\UidProcessor;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\FederationRequest;
use MatDave\ActivityPub\Utils\FederationResponse;
use MODX\Revolution\modX;

return static function (ContainerBuilder $containerBuilder, array $settings) {
    $containerBuilder->addDefinitions([
        'settings' => $settings,

        Configuration::class => function (ContainerInterface $c) {
            $settings = $c->get('settings');
            return new Configuration($settings);
        },

        LoggerInterface::class => function (ContainerInterface $c) {
            $settings = $c->get('settings');

            $loggerSettings = $settings['logger'];
            $logger = new Logger($loggerSettings['name']);

            $processor = new UidProcessor();
            $logger->pushProcessor($processor);

            $handler = new StreamHandler($loggerSettings['path'], $loggerSettings['level']);
            $logger->pushHandler($handler);

            return $logger;
        },

        modX::class => function (ContainerInterface $c) {
            $modx = new modX();
            $modx->initialize('web');
            // the API never runs handleRequest(), so modX::$request stays null
            // (modX.php:86) — makeUrl() and the request-aware internals need it
            $modx->getRequest();
            // site content renders through the full parser: snippets and their
            // redirects need a complete, neutral front-end request/response
            $modx->request = new FederationRequest($modx);
            $modx->response = new FederationResponse($modx);
            return $modx;
        },

        ClientInterface::class => function (ContainerInterface $c) {
            // every federation request stays on public addresses (no SSRF)
            return \MatDave\ActivityPub\Utils\PublicAddressGuard::client(['timeout' => 10]);
        },

        RequestFactoryInterface::class => function (ContainerInterface $c) {
            $modx = $c->get(modX::class);
            return $modx->services->get(RequestFactoryInterface::class);
        },

        Delivery::class => function (ContainerInterface $c) {
            return new Delivery($c->get(modX::class), $c->get(ClientInterface::class));
        }
    ]);
};
