<?php

declare(strict_types=1);

namespace PhpHono\Tests\Integration;

use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Middleware\Psr15;
use PhpHono\Tests\Fixtures\Greeting;
use PhpHono\Tests\Fixtures\Identity;
use PhpHono\Tests\Fixtures\User;
use PhpHono\Tests\Unit\BodyStoreTest;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Testo\Assert;
use Testo\Test;
use WeakReference;

#[Test]
final class LifecycleTest
{
    /**
     * The shared-container, bridge and cleanup sequence is one integration scenario.
     * @mago-expect lint:halstead
     */
    public function testBootstrapDiMapperAndRepeatedRequestsReleaseState(): void
    {
        $handler = new Greeting('hello ');
        $container = new class($handler) implements ContainerInterface {
            public int $calls = 0;

            public function __construct(
                private readonly Greeting $handler,
            ) {}

            public function get(string $id): Greeting
            {
                ++$this->calls;
                if (!$this->has($id)) {
                    throw new LogicException('Unknown service');
                }
                return $this->handler;
            }

            public function has(string $id): bool
            {
                return $id === Greeting::class;
            }
        };
        $app = new Hono();
        $references = [];
        $cleanup = 0;
        $app->use('*', static function (Context $c, callable $next) use (&$references, &$cleanup): void {
            $references[] = WeakReference::create($c);
            try {
                $next();
            } finally {
                Assert::null($c->req->raw()->getAttribute(Identity::class));
                ++$cleanup;
            }
        });
        $app->use('*', Psr15::wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface
            {
                $name = $r->getHeaderLine('X-User');
                return $h->handle(
                    $name === ''
                        ? $r->withoutAttribute(Identity::class)
                        : $r->withAttribute(Identity::class, new User($name)),
                );
            }
        }));
        $app->use('*', static function (Context $c, callable $next) use (&$references): ?ResponseInterface {
            $c->set(Identity::class, null);
            $identity = $c->req->raw()->getAttribute(Identity::class);
            if (!$identity instanceof Identity) {
                return $c->text('Unauthorized', 401);
            }
            $references[] = WeakReference::create($identity);
            $c->set(Identity::class, $identity);
            $next();
            return null;
        });
        $app->get('/', $container->get(Greeting::class));
        $app->get('/error', static fn(Context $c): object => $c->extension(Greeting::class));
        for ($index = 0; $index < 300; ++$index) {
            $name = ($index % 3) === 0 ? '' : 'user-' . $index;
            $error = ($index % 5) === 0;
            $response = $app->request($error ? '/error' : '/', ['headers' => ['X-User' => $name]]);
            $expected = $error ? 500 : 200;
            Assert::same($response->getStatusCode(), $name === '' ? 401 : $expected);
            if ($response->getStatusCode() === 200) {
                Assert::same((string) $response->getBody(), 'hello ' . $name);
            }
        }
        gc_collect_cycles();
        Assert::same($container->calls, 1);
        Assert::same($cleanup, 300);
        foreach ($references as $reference) {
            Assert::null($reference->get());
        }
    }

    public function testNonSeekableBodyThroughMixedReaderChain(): void
    {
        $app = new Hono();
        $app->use('*', static function (Context $c, callable $next): void {
            Assert::same($c->req->text(), '{"value":42}');
            $next();
        });
        $app->use('*', Psr15::wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface
            {
                Assert::same($r->getBody()->getContents(), '{"value":42}');
                return $h->handle($r->withParsedBody(['parsed' => true]));
            }
        }));
        $app->post('/', static function (Context $c): ResponseInterface {
            Assert::same($c->req->raw()->getParsedBody(), ['parsed' => true]);
            return $c->json($c->req->json());
        });
        $request = new Psr17Factory()
            ->createServerRequest('POST', 'http://localhost/')
            ->withBody(BodyStoreTest::nonSeekable('{"value":42}'));
        Assert::same((string) $app->handle($request)->getBody(), '{"value":42}');
    }
}
