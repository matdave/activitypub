<?php

namespace MatDave\ActivityPub\Api\Controllers\WebFinger;

use MatDave\ActivityPub\Api\Controllers\Restful;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

class HostMeta extends Restful
{
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $host = parse_url(rtrim($this->modx->config['site_url'], '/'), PHP_URL_HOST);
        $basePathManage = $this->config->get('base_path_manage', '/activitypub');

        $template = 'https://' . $host . $basePathManage . '/webfinger?resource={uri}';

        // XRD document, deliberately not run through the JSON responder
        $xrd = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0">'
            . '<Link rel="lrdd" template="' . $template . '"/>'
            . '</XRD>';

        $response = new Response();
        $response->getBody()->write($xrd);

        return $response->withHeader('Content-Type', 'application/xrd+xml;charset=utf-8');
    }
}
