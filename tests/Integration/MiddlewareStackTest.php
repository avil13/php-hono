<?php

declare(strict_types=1);

namespace PhpHono\Tests\Integration;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Middleware\BearerAuth;
use PhpHono\Middleware\BodyLimit;
use PhpHono\Middleware\Cors;
use PhpHono\Middleware\Csrf;
use PhpHono\Middleware\Psr15;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Testo\Assert;
use Testo\Test;

#[Test]
final class MiddlewareStackTest
{
    public function testCorsWrapsAuthenticationAndCsrfOnPreflightRejectionAndSuccess(): void
    {
        $calls = 0;
        $app = new Hono();
        $app->use(
            '*',
            new Cors(
                origin: ['https://app.example.test', 'https://other.example.test'],
                allowMethods: ['POST'],
                allowHeaders: ['Authorization', 'Content-Type'],
                credentials: true,
            ),
        );
        $app->use('*', BearerAuth::token('valid-token'));
        $app->use('*', new Csrf(origins: ['https://app.example.test'], fetchSites: []));
        $app->post('/submit', static function (Context $context) use (&$calls): ResponseInterface {
            $calls++;
            return $context->text('created', 201);
        });

        $preflight = $app->request('/submit', [
            'method' => 'OPTIONS',
            'headers' => [
                'Origin' => 'https://app.example.test',
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Authorization, Content-Type',
            ],
        ]);
        Assert::same($preflight->getStatusCode(), 204);
        Assert::same($preflight->getHeaderLine('Access-Control-Allow-Methods'), 'POST');
        Assert::same($preflight->getHeaderLine('Access-Control-Allow-Origin'), 'https://app.example.test');
        Assert::same($calls, 0);

        $unauthorized = $app->request('/submit', [
            'method' => 'POST',
            'headers' => [
                'Origin' => 'https://app.example.test',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        ]);
        Assert::same($unauthorized->getStatusCode(), 401);
        Assert::same($unauthorized->getHeaderLine('WWW-Authenticate'), 'Bearer realm="Restricted"');
        Assert::same($unauthorized->getHeaderLine('Access-Control-Allow-Origin'), 'https://app.example.test');
        Assert::same($unauthorized->getHeaderLine('Access-Control-Allow-Credentials'), 'true');
        Assert::same($calls, 0); // @phpstan-ignore staticMethod.alreadyNarrowedType (The request can invoke the callback.)

        $forbidden = $app->request('/submit', [
            'method' => 'POST',
            'headers' => [
                'Authorization' => 'Bearer valid-token',
                'Origin' => 'https://other.example.test',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        ]);
        Assert::same($forbidden->getStatusCode(), 403);
        Assert::same($forbidden->getHeaderLine('Access-Control-Allow-Origin'), 'https://other.example.test');
        Assert::same($calls, 0); // @phpstan-ignore staticMethod.alreadyNarrowedType (The request can invoke the callback.)

        $accepted = $app->request('/submit', [
            'method' => 'POST',
            'headers' => [
                'Authorization' => 'Bearer valid-token',
                'Origin' => 'https://app.example.test',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body' => 'value=one',
        ]);
        Assert::same($accepted->getStatusCode(), 201);
        Assert::same((string) $accepted->getBody(), 'created');
        Assert::same($accepted->getHeaderLine('Access-Control-Allow-Origin'), 'https://app.example.test');
        Assert::same($calls, 1);
    }

    public function testBodyLimitPrecedesPsrReadsAndKeepsNonSeekableInputReplayable(): void
    {
        $reader = new class implements MiddlewareInterface {
            public int $calls = 0;

            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                $this->calls++;
                $body = $request->getBody()->getContents();
                $request->getBody()->rewind();
                Assert::same($request->getBody()->getContents(), $body);
                return $handler->handle($request->withAttribute('psr-body', $body));
            }
        };
        $calls = 0;
        $app = new Hono();
        $app->use('*', new BodyLimit(maxBytes: 5), Psr15::wrap($reader));
        $app->post('/', static function (Context $context) use (&$calls): ResponseInterface {
            $calls++;
            $first = $context->req->text();
            return $context->json([
                'psr' => $context->req->raw()->getAttribute('psr-body'),
                'first' => $first,
                'second' => $context->req->text(),
                'raw' => $context->req->raw()->getBody()->getContents(),
            ]);
        });

        $oversized = self::nonSeekableRequest('longer');
        try {
            Assert::same($app->handle($oversized)->getStatusCode(), 413);
            Assert::same($reader->calls, 0);
            Assert::same($calls, 0);
        } finally {
            $oversized->getBody()->close();
        }

        $request = self::nonSeekableRequest('hello');
        try {
            $response = $app->handle($request);
            Assert::same($response->getStatusCode(), 200);
            Assert::same(
                (string) $response->getBody(),
                '{"psr":"hello","first":"hello","second":"hello","raw":"hello"}',
            );
            Assert::same($reader->calls, 1);
            Assert::same($calls, 1);
        } finally {
            $request->getBody()->close();
        }
    }

    private static function nonSeekableRequest(string $bytes): ServerRequestInterface
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        Assert::true($pair !== false);
        fwrite($pair[0], $bytes);
        fclose($pair[0]);
        $factory = new Psr17Factory();
        $body = $factory->createStreamFromResource($pair[1]);
        Assert::false($body->isSeekable());
        return $factory->createServerRequest('POST', 'http://localhost/')->withBody($body);
    }
}
