<?php

namespace MatDave\ActivityPub\Api\Controllers;

use MODX\Revolution\modX;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActorDirectory;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use MatDave\ActivityPub\Api\Transformers\Transformer;
use MatDave\ActivityPub\Api\Transformers\xPDOObjectTransformer;
use MatDave\ActivityPub\Api\TypeCast\Caster;

abstract class Restful implements RequestHandlerInterface
{
    /** @var \DI\FactoryInterface */
    private $factoryInterface;

    /** @var int */
    private int $expires = 3600;

    protected static $transformer = xPDOObjectTransformer::class;

    /** @var modX */
    protected $modx;

    /** @var Configuration */
    protected $config;

    protected $cacheResponse = true;

    /** @see moderatedResponse() */
    private bool $moderated = false;

    /** The Cache-Control of a moderated public document */
    public const MODERATED_CACHE = 'public, max-age=0, must-revalidate';

    /** @var string */
    protected $contentType = 'application/activity+json';

    protected ?AccessControl $accessControl = null;

    private ?ActorDirectory $actorDirectory = null;

    public function __construct(modX $modx, \DI\FactoryInterface $factoryInterface, Configuration $config)
    {
        $this->factoryInterface = $factoryInterface;
        $this->modx = $modx;
        $this->config = $config;
    }

    /** The access policy of the content endpoints, one instance per request. */
    protected function access(): AccessControl
    {
        return $this->accessControl ??= new AccessControl($this->modx);
    }

    /** Test seam: inject the access policy with a recorded HTTP client. */
    public function setAccessControl(?AccessControl $accessControl): void
    {
        $this->accessControl = $accessControl;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $action = static::class;
        $method = strtolower($request->getMethod());
        if (method_exists($this, $method)) {
            return $this->{$method}($request);
        }

        throw RestfulException::notImplemented();
    }

    /**
     * Merge url params and query params
     *
     * @param  ServerRequestInterface  $request
     * @param  array  $defaultParams
     * @param  array  $paramsCast
     *
     * @return array
     * @throws \MatDave\ActivityPub\Api\Exceptions\RestfulException
     */
    protected function getParams(ServerRequestInterface $request, array $defaultParams = [], array $paramsCast = [], array $paramLimits = []): array
    {
        $urlParams = $request->getAttribute('params', '');

        $parsedParams = [];

        if ($urlParams !== null) {
            $params = explode('/', $urlParams);
            foreach ($params as $param) {
                $exploded = explode(':', $param);
                if (isset($exploded[1])) {
                    $parsedParams[$exploded[0]] = $exploded[1];
                }
            }
        }

        // a host may drop the query string before PHP sees it (rewrite
        // without QSA), so the raw URI query is an additional source;
        // $_GET still wins when both exist, path segments override both
        $uriParams = [];
        $query = $request->getUri()->getQuery();
        if ($query !== '') {
            parse_str($query, $uriParams);
        }

        $allParams = array_merge($defaultParams, $uriParams, $request->getQueryParams(), $parsedParams);

        try {
            Caster::castArray($allParams, $paramsCast);
        } catch (\Exception $e) {
            throw RestfulException::internalServerError(['message' => $e->getMessage()]);
        }

        $checkParamLimits = $request->getAttribute('checkParamLimits', true);
        if ($checkParamLimits && !empty($paramLimits)) {
            foreach ($paramLimits as $key => $limits) {
                if (!isset($allParams[$key])) {
                    continue;
                }

                foreach ($limits as $name => $value) {
                    switch ($name) {
                        case 'min':
                            if ($allParams[$key] < $value) {
                                throw RestfulException::badRequest(['query' => $key]);
                            }
                            break;
                        case 'max':
                            if ($allParams[$key] > $value) {
                                throw RestfulException::badRequest(['query' => $key]);
                            }
                            break;
                    }
                }
            }
        }

        return $allParams;
    }

    /**
     * @param ServerRequestInterface $request
     * @param array|\Iterator $collection
     * @param Transformer|null $transformer
     * @param array $meta
     * @param array $params
     * @return ResponseInterface
     */
    protected function respondWithCollection(ServerRequestInterface $request, $collection, $transformer = null, array $transformerParams = [], array $meta = [], array $params = []): ResponseInterface
    {
        $transformer = $this->factoryInterface->make($transformer ?: static::$transformer);
        $data = $transformer->transformCollection($collection, $transformerParams);

        $total = $meta['total'] ?? count($data);
        $returned = count($data);
        $page = (isset($params['page'])) ? (int)$params['page'] : 1;
        $limit = (isset($params['limit'])) ? (int)$params['limit'] : 0;

        $hasMore = false;
        if ($limit !== 0) {
            $hasMore = (($page - 1) * $limit + $returned) < $total;
        }

        return $this->respond($request, [
            'total' => (int)$total,
            'hasMore' => $hasMore,
            'returned' => (int)$returned,
            'params' => $params,
            'data' => $data
        ]);
    }

    protected function respondWithItem(
        ServerRequestInterface $request,
        $item,
        $transformer = null,
        array $transformerParams = []
    ): ResponseInterface {
        $transformer = $this->factoryInterface->make($transformer ?: static::$transformer);
        $data = $transformer->transformItem($item, $transformerParams);

        return $this->respond($request, $data);
    }

    protected function respond(ServerRequestInterface $request, array $data): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode($data));
        if ($this->moderated && $request->getMethod() === 'GET') {
            $response = $response->withHeader('Cache-Control', self::MODERATED_CACHE)
            ->withHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time()))
            ->withoutHeader('Pragma');
        } elseif ($this->cacheResponse &&
            $request->getMethod() === 'GET'
        ) {
            $response = $response->withHeader('Cache-Control', 'public, max-age='. $this->expires)
            ->withHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time() + $this->expires))
            ->withHeader('Pragma', 'cache');
        } else {
            $response = $response->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->withHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time() - $this->expires))
            ->withHeader('Pragma', 'no-cache');
        }
        return $response
            ->withHeader('Content-Type', $this->contentType . ';charset=utf-8');
    }

    protected function idOrAlias(ServerRequestInterface $request): array
    {
        $alias = $request->getAttribute('alias');
        $condition = ['id' => $request->getAttribute('id')];

        if ($alias !== null) {
            $condition = ['alias' => $alias];
        }
        return $condition;
    }

    protected function cacheResponse(bool $cacheResponse = true): void
    {
        $this->cacheResponse = $cacheResponse;
    }

    /**
     * Mark the response of this request as moderated content: replies,
     * likes, shares and their counts (mutes, blocked terms, held
     * interactions) or a post under outbound approval. A mute, a term or a
     * review takes effect at once on the server, so a shared cache may keep
     * the document but must revalidate it on every use instead of serving
     * a copy up to an hour stale. A restricted response still becomes
     * private through AccessControl::privateResponse().
     */
    protected function moderatedResponse(): void
    {
        $this->moderated = true;
    }

    /**
     * The actor the route alias names — current username or retired one —
     * or a 404. The one actor resolution of the content endpoints.
     */
    protected function actorForAlias(ServerRequestInterface $request): Actor
    {
        $alias = $request->getAttribute('alias');
        $actor = is_string($alias) ? $this->getActorDirectory()->forUsername($alias) : null;
        if (!$actor instanceof Actor) {
            throw RestfulException::notFound();
        }
        return $actor;
    }

    /**
     * The 301 of a request that used a retired username: the Location is the
     * actor's current owner URI plus the requested path remainder and query,
     * so /users/old/outbox?page=2 lands on /users/new/outbox?page=2. Null
     * when the request already used the current name.
     *
     * A 301 is only ever built for a GET; a POST must never be redirected
     * (the body and the signature would be lost), see Inbox::post().
     */
    protected function canonicalActorRedirect(ServerRequestInterface $request, Actor $actor): ?ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return null;
        }
        $alias = $request->getAttribute('alias');
        $canonical = (string)$actor->get('username');
        if (!is_string($alias) || $alias === '' || $alias === $canonical) {
            return null;
        }
        $location = Service::ownerUriFor($this->modx, $canonical) . $this->pathSuffix($request, $alias);
        $query = $request->getUri()->getQuery();
        if ($query !== '') {
            $location .= '?' . $query;
        }
        return (new Response(301))
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'public, max-age=' . $this->expires)
            ->withHeader('Vary', 'Accept');
    }

    /**
     * Everything the requested path carries after its /users/{alias}
     * segment, e.g. /outbox or /posts/7/replies; empty for the actor itself.
     */
    private function pathSuffix(ServerRequestInterface $request, string $alias): string
    {
        $path = $request->getUri()->getPath();
        $pattern = '~^.*?/users/' . preg_quote($alias, '~') . '(?=/|$)~';
        if (!preg_match($pattern, $path, $matches)) {
            return '';
        }
        return substr($path, strlen($matches[0]));
    }

    protected function getActorDirectory(): ActorDirectory
    {
        return $this->actorDirectory ??= new ActorDirectory($this->modx);
    }
}
