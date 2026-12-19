<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Http\ResponseFactory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class ResponseFactoryTest
{
    public function testAlternativeGuzzlePsr7Implementation(): void
    {
        $factory = new HttpFactory();
        $app = new Hono(responseFactory: $factory, streamFactory: $factory);
        $app->post('/echo', static fn(Context $c): ResponseInterface => $c->json($c->req->json(), 201));
        $request = $factory
            ->createServerRequest('POST', 'https://example.test/echo')
            ->withBody($factory->createStream('{"from":"Guzzle"}'));
        $response = $app->handle($request);
        Assert::instanceOf($response, Response::class);
        Assert::same($response->getStatusCode(), 201);
        Assert::same((string) $response->getBody(), '{"from":"Guzzle"}');
    }

    public function testInjectedFactoryAndJsonFailure(): void
    {
        $factory = new class implements ResponseFactoryInterface {
            public int $calls = 0;

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                ++$this->calls;
                return new Psr17Factory()
                    ->createResponse($code, $reasonPhrase)
                    ->withHeader('X-Factory', 'custom');
            }
        };
        $app = new Hono(responseFactory: $factory, streamFactory: new Psr17Factory());
        $app->get('/', static fn(Context $c): ResponseInterface => $c->json(['text' => 'Привет / 世界']));
        $app->get('/error', static fn(Context $c): ResponseInterface => $c->json(NAN));
        $response = $app->request('https://never-contacted.invalid/');
        Assert::same((string) $response->getBody(), '{"text":"Привет / 世界"}');
        Assert::same($response->getHeaderLine('X-Factory'), 'custom');
        Assert::same($app->request('/error')->getStatusCode(), 500);
        Assert::same($factory->calls, 2);
    }

    public function testHeaderInjectionIsRejected(): void
    {
        Expect::exception(InvalidArgumentException::class);
        new ResponseFactory()->create(headers: ['Location' => "/safe\r\nX-Injected: yes"]);
    }

    public function testUnsupportedRequestOptionsAreRejected(): void
    {
        Expect::exception(InvalidArgumentException::class);
        new Hono()->request('/', ['unsupported' => true]);
    }
}
