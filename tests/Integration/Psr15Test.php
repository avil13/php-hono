<?php

declare(strict_types=1);

namespace PhpHono\Tests\Integration;

use Closure;
use Middlewares\ResponseTime;
use Middlewares\Uuid;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Middleware\Psr15;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;
use Testo\Assert;
use Testo\Test;
use Throwable;

#[Test]
final class Psr15Test
{
    public function testRealPackagesOnSuccessNotFoundErrorAndHead(): void
    {
        $app = new Hono();
        $app->use('*', Psr15::wrap(new ResponseTime()), Psr15::wrap(new Uuid()));
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text($c->req->header('X-Uuid') ?? 'missing'));
        $app->get('/error', static function (): never {
            throw new RuntimeException('private');
        });
        $previous = null;
        foreach ([
            ['/',       'GET',  200],
            ['/absent', 'GET',  404],
            ['/error',  'GET',  500],
            ['/',       'HEAD', 200],
        ] as [$path, $method, $status]) {
            $response = $app->request($path, ['method' => $method]);
            $uuid = $response->getHeaderLine('X-Uuid');
            Assert::same($response->getStatusCode(), $status);
            Assert::string($uuid)->matchesRegex(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            );
            Assert::notSame($uuid, $previous);
            Assert::string($response->getHeaderLine('X-Response-Time'))->matchesRegex('/^[0-9]+\.[0-9]{3}ms$/D');
            if ($path === '/') {
                Assert::same((string) $response->getBody(), $method === 'HEAD' ? '' : $uuid);
            }
            $previous = $uuid;
        }
    }

    public function testAttributesBodyReplayAndExactHeaderRemoval(): void
    {
        $app = new Hono();
        $app->use('*', static function (Context $c, callable $next): void {
            Assert::same($c->req->text(), 'original');
            $next();
            Assert::null($c->req->raw()->getAttribute('identity'));
            Assert::same($c->get('mapped-identity'), 'alice');
        });
        $app->use(
            '*',
            Psr15::wrap(self::middleware(static function (
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                Assert::same($request->getBody()->getContents(), 'original');
                $response = $handler->handle($request->withAttribute('identity', 'alice'));
                return $response->withoutHeader('Set-Cookie')->withoutHeader('X-Remove')->withHeader('X-Psr', 'yes');
            })),
        );
        $app->post('/', static function (Context $c): ResponseInterface {
            $c->set('mapped-identity', $c->req->raw()->getAttribute('identity'));
            Assert::same($c->req->text(), 'original');
            return $c->text('ok', 200, ['Set-Cookie' => ['secret=1'], 'X-Remove' => 'yes']);
        });
        $response = $app->request('/', ['method' => 'POST', 'body' => 'original']);
        Assert::same($response->getStatusCode(), 200);
        Assert::false($response->hasHeader('Set-Cookie'));
        Assert::false($response->hasHeader('X-Remove'));
        Assert::same($response->getHeaderLine('X-Psr'), 'yes');
    }

    public function testReplacementBodyInvalidatesJsonAndEnforcesLimit(): void
    {
        $app = new Hono(maxBodySize: 32);
        $app->use('*', static function (Context $c, callable $next): void {
            Assert::instanceOf($c->req->json(), stdClass::class);
            $next();
        });
        $app->use(
            '*',
            Psr15::wrap(self::middleware(static function (
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                $body = new Psr17Factory()->createStream('{"new":true}');
                return $handler->handle($request->withBody($body));
            })),
        );
        $app->post('/', static fn(Context $c): ResponseInterface => $c->json($c->req->json()));
        Assert::same(
            (string) $app->request('/', ['method' => 'POST', 'body' => '{"old":true}'])->getBody(),
            '{"new":true}',
        );

        $limited = new Hono(maxBodySize: 3);
        $limited->use(
            '*',
            Psr15::wrap(self::middleware(static fn(
                ServerRequestInterface $r,
                RequestHandlerInterface $h,
            ): ResponseInterface => $h->handle($r->withBody(new Psr17Factory()->createStream('long'))))),
        );
        $limited->post('/', static fn(Context $c): ResponseInterface => $c->text('not reached'));
        Assert::same($limited->request('/', ['method' => 'POST'])->getStatusCode(), 413);
    }

    public function testShortCircuitAndDoubleHandleAndRewrite(): void
    {
        $app = new Hono();
        $app->use(
            '*',
            Psr15::wrap(self::middleware(static fn(): ResponseInterface => new Psr17Factory()->createResponse(401))),
        );
        $app->get('/', static function (): never {
            Assert::fail('Short circuit must not invoke endpoint');
        });
        Assert::same($app->request('/')->getStatusCode(), 401);

        foreach (['repeat', 'rewrite'] as $mode) {
            $invalid = new Hono();
            $invalid->use(
                '*',
                Psr15::wrap(self::middleware(static function (
                    ServerRequestInterface $r,
                    RequestHandlerInterface $h,
                ) use ($mode): ResponseInterface {
                    if ($mode === 'rewrite') {
                        return $h->handle($r->withMethod('POST'));
                    }
                    $h->handle($r);
                    return $h->handle($r);
                })),
            );
            $invalid->get('/', static fn(Context $c): ResponseInterface => $c->text('ok'));
            Assert::same($invalid->request('/')->getStatusCode(), 500);
        }
    }

    public function testPsrErrorMiddlewareReceivesHandledResponse(): void
    {
        $app = new Hono();
        $app->use(
            '*',
            Psr15::wrap(self::middleware(static function (
                ServerRequestInterface $r,
                RequestHandlerInterface $h,
            ): ResponseInterface {
                try {
                    return $h->handle($r)->withHeader('X-After', 'yes');
                } catch (Throwable) {
                    Assert::fail('Endpoint error must already be handled by Hono');
                }
            })),
        );
        $app->get('/', static function (): never {
            throw new RuntimeException('secret');
        });
        $response = $app->request('/');
        Assert::same($response->getStatusCode(), 500);
        Assert::same($response->getHeaderLine('X-After'), 'yes');
    }

    public function testExternalPsrMiddlewareMayRewriteBeforeRouting(): void
    {
        $app = new Hono();
        $app->post('/target', static fn(Context $c): ResponseInterface => $c->text('rewritten'));
        $request = new Psr17Factory()->createServerRequest('GET', 'https://example.test/source');
        $middleware = self::middleware(static fn(
            ServerRequestInterface $r,
            RequestHandlerInterface $h,
        ): ResponseInterface => $h->handle($r->withMethod('POST')->withUri($r->getUri()->withPath('/target'))));
        Assert::same((string) $middleware->process($request, $app)->getBody(), 'rewritten');
    }

    /** @param callable(ServerRequestInterface, RequestHandlerInterface): ResponseInterface $callback */
    private static function middleware(callable $callback): MiddlewareInterface
    {
        return new class(Closure::fromCallable($callback)) implements MiddlewareInterface {
            /** @param Closure(ServerRequestInterface, RequestHandlerInterface): ResponseInterface $callback */
            public function __construct(
                private readonly Closure $callback,
            ) {}

            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                return ($this->callback)($request, $handler);
            }
        };
    }
}
