<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use JMac\Testing\Double;
use Nyholm\Psr7\Stream;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Http\StreamingBody;
use PhpHono\HttpException;
use PhpHono\Middleware\BasicAuth;
use PhpHono\Middleware\BearerAuth;
use PhpHono\Middleware\Compress;
use PhpHono\Middleware\Csrf;
use PhpHono\Middleware\ETag;
use PhpHono\Middleware\MethodNotAllowed;
use PhpHono\Middleware\TrailingSlash;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Related middleware cases share setup while keeping their HTTP assertions independent.
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class AdvancedMiddlewareTest
{
    public function testBasicAuthParsesCredentialsAndShortCircuitsFailures(): void
    {
        $app = new Hono();
        $calls = 0;
        $app->use('*', BasicAuth::credentials('admin', 'pass:word', 'Members'));
        $app->get('/', static function (Context $context) use (&$calls): ResponseInterface {
            $calls++;
            return $context->text('secret');
        });
        foreach ([
            '',
            'Basic ???',
            'Basic ' . base64_encode('no-colon'),
            'Basic ' . base64_encode('admin:wrong'),
        ] as $authorization) {
            $response = $app->request('/', ['headers' => ['Authorization' => $authorization]]);
            Assert::same($response->getStatusCode(), 401);
            Assert::same($response->getHeaderLine('WWW-Authenticate'), 'Basic realm="Members", charset="UTF-8"');
            Assert::same((string) $response->getBody(), 'Unauthorized');
        }
        Assert::same($calls, 0);
        $response = $app->request('/', ['headers' => ['Authorization' => 'basic ' . base64_encode('admin:pass:word')]]);
        Assert::same($response->getStatusCode(), 200);
        Assert::same($calls, 1);
    }

    public function testBearerAuthDoesNotRunEndpointForMalformedOrInvalidTokens(): void
    {
        $app = new Hono();
        $app->use('*', BearerAuth::token('a-token_~+/=='));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('accepted'));
        foreach (['', 'Bearer bad token', 'Bearer wrong', 'Basic a-token_~+/=='] as $authorization) {
            Assert::same($app->request('/', ['headers' => ['Authorization' => $authorization]])->getStatusCode(), 401);
        }
        Assert::same(
            $app->request('/', ['headers' => ['Authorization' => 'Bearer a-token_~+/==']])->getStatusCode(),
            200,
        );
    }

    public function testVerifierFailureUsesTheApplicationErrorBoundaryWithoutExposingCredentials(): void
    {
        $app = new Hono();
        $app->use('*', new BearerAuth(static function (): bool {
            throw new RuntimeException('backend failure');
        }));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('never'));
        $response = $app->request('/', ['headers' => ['Authorization' => 'Bearer private-token']]);
        Assert::same($response->getStatusCode(), 500);
        Assert::same((string) $response->getBody(), 'Internal Server Error');
    }

    /** @return iterable<string, array{string, array<string, string>, int}> */
    public static function csrfRequests(): iterable
    {
        yield 'safe GET' => ['GET', [], 200];
        yield 'lowercase safe method follows dispatcher' => ['get', [], 200];
        yield 'missing form headers' => ['POST', [], 403];
        yield 'same origin default port' => ['POST', ['Origin' => 'http://localhost:80'], 200];
        yield 'wrong scheme' => ['POST', ['Origin' => 'https://localhost'], 403];
        yield 'wrong port' => ['POST', ['Origin' => 'http://localhost:8080'], 403];
        yield 'null origin' => ['POST', ['Origin' => 'null'], 403];
        yield 'same-origin metadata' => ['POST', ['Sec-Fetch-Site' => 'same-origin'], 200];
        yield 'same-site metadata is not default' => ['POST', ['Sec-Fetch-Site' => 'same-site'], 403];
        yield 'Hono accepts either successful check' => [
            'POST',
            ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://elsewhere.test'],
            200,
        ];
        yield 'JSON is not a browser form type' => ['POST', ['Content-Type' => 'application/json'], 200];
        yield 'multipart cross origin' => [
            'POST',
            ['Content-Type' => 'multipart/form-data; boundary=x', 'Origin' => 'https://elsewhere.test'],
            403,
        ];
        yield 'proxy header cannot change request origin' => [
            'POST',
            [
                'Origin' => 'https://elsewhere.test',
                'X-Forwarded-Host' => 'elsewhere.test',
                'X-Forwarded-Proto' => 'https',
            ],
            403,
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('csrfRequests')]
    public function testCsrfOriginAndFetchMetadataPolicy(string $method, array $headers, int $status): void
    {
        $app = new Hono();
        $app->use('*', new Csrf());
        $app->all('/', static fn(Context $context): ResponseInterface => $context->text('accepted'));
        Assert::same($app->request('/', ['method' => $method, 'headers' => $headers])->getStatusCode(), $status);
    }

    public function testCsrfExplicitOriginAllowList(): void
    {
        $app = new Hono();
        $app->use('*', new Csrf(['https://trusted.test'], []));
        $app->post('/', static fn(Context $context): ResponseInterface => $context->text('accepted'));
        Assert::same(
            $app->request('/', [
                'method' => 'POST',
                'headers' => ['Origin' => 'https://trusted.test:443'],
            ])->getStatusCode(),
            200,
        );
        Assert::same(
            $app->request('/', ['method' => 'POST', 'headers' => ['Origin' => 'http://localhost']])->getStatusCode(),
            403,
        );
    }

    public function testEtagEmptyBodyMultipleValidatorsAnd304Headers(): void
    {
        $app = new Hono();
        $app->use('*', new ETag());
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('', 200, [
            'Cache-Control' => 'private',
            'X-Retained' => 'yes',
        ]));
        $first = $app->request('/');
        $tag = '"' . hash('sha256', data: '') . '"';
        Assert::same($first->getHeaderLine('ETag'), $tag);
        $cached = $app->request('/', ['headers' => ['If-None-Match' => '"other", W/' . $tag]]);
        Assert::same($cached->getStatusCode(), 304);
        Assert::same((string) $cached->getBody(), '');
        Assert::same($cached->getHeaderLine('Cache-Control'), 'private');
        Assert::same($cached->getHeaderLine('X-Retained'), 'yes');
        Assert::false($cached->hasHeader('Content-Length'));
        Assert::false($cached->hasHeader('Content-Type'));
    }

    public function testEtagHandlesQuotedCommasAndHeadWithoutReadingTheBody(): void
    {
        $app = new Hono();
        $app->use('*', new ETag());
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('body', 200, [
            'ETag' => '"one,two"',
        ]));
        $response = $app->request('/', ['method' => 'HEAD', 'headers' => ['If-None-Match' => '"other", W/"one,two"']]);
        Assert::same($response->getStatusCode(), 304);
        Assert::same((string) $response->getBody(), '');
    }

    public function testEtagPreservesCursorAndSkipsNonSuccessResponses(): void
    {
        $body = Stream::create('abcdef');
        $body->seek(2);
        $app = new Hono();
        $app->use('*', new ETag(weak: true));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->body($body));
        $app->get('/missing', static fn(Context $context): ResponseInterface => $context->text('missing', 404));
        Assert::same($app->request('/')->getHeaderLine('ETag'), 'W/"' . hash('sha256', data: 'abcdef') . '"');
        Assert::same($body->tell(), 2);
        Assert::false($app->request('/missing')->hasHeader('ETag'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function encodings(): iterable
    {
        yield 'gzip' => ['gzip', 'gzip'];
        yield 'gzip zero overrides wildcard' => ['gzip;q=0, *;q=1', ''];
        yield 'wildcard' => ['*;q=0.5', 'gzip'];
        yield 'unsupported only' => ['br', ''];
        yield 'invalid quality' => ['gzip;q=9', ''];
        yield 'identity preferred' => ['gzip;q=0.3, identity;q=1', ''];
        yield 'gzip preferred' => ['gzip;q=0.9, identity;q=0.2', 'gzip'];
    }

    #[DataProvider('encodings')]
    public function testCompressionNegotiationAndRepresentationTag(string $acceptEncoding, string $encoding): void
    {
        $body = str_repeat('compressible ', times: 200);
        $app = new Hono();
        $app->use('*', new ETag());
        $app->use('*', new Compress(minimumLength: 0));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text($body, 200, [
            'Vary' => 'Origin',
        ]));
        $response = $app->request('/', ['headers' => ['Accept-Encoding' => $acceptEncoding]]);
        $bytes = (string) $response->getBody();
        Assert::same($response->getHeaderLine('Content-Encoding'), $encoding);
        Assert::same($encoding === 'gzip' ? gzdecode($bytes) : $bytes, $body);
        Assert::same($response->getHeaderLine('ETag'), '"' . hash('sha256', $bytes) . '"');
        Assert::same($response->getHeaderLine('Vary'), 'Origin, Accept-Encoding');
        if ($encoding === 'gzip') {
            Assert::same($response->getHeaderLine('Content-Length'), (string) strlen($bytes));
        }
    }

    public function testCompressionWeakensAnExistingRepresentationTagAndPreservesVaryOn304(): void
    {
        $app = new Hono();
        $app->use('*', new Compress(minimumLength: 0));
        $app->use('*', new ETag());
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('abc'));
        $first = $app->request('/', ['headers' => ['Accept-Encoding' => 'gzip']]);
        Assert::same($first->getHeaderLine('ETag'), 'W/"' . hash('sha256', data: 'abc') . '"');
        $cached = $app->request('/', ['headers' => [
            'Accept-Encoding' => 'gzip',
            'If-None-Match' => $first->getHeaderLine('ETag'),
        ]]);
        Assert::same($cached->getStatusCode(), 304);
        Assert::same($cached->getHeaderLine('Vary'), 'Accept-Encoding');
        Assert::false($cached->hasHeader('Content-Encoding'));
    }

    public function testBodyTransformsDoNotReadNonSeekableBodies(): void
    {
        $body = Double::for(StreamInterface::class);
        $body->allows('isReadable')->returns(true);
        $body->allows('isSeekable')->returns(false);
        $body->expects('read')->never();
        $app = new Hono();
        $app->use('*', new ETag(), new Compress(minimumLength: 0));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->body($body));
        $response = $app->request('/', ['headers' => ['Accept-Encoding' => 'gzip']]);
        Assert::false($response->hasHeader('ETag'));
        Assert::false($response->hasHeader('Content-Encoding'));
        Assert::same($response->getBody(), $body);
    }

    public function testBodyTransformsNeverStartStreamingProducers(): void
    {
        $started = 0;
        $app = new Hono();
        $app->use('*', new ETag(), new Compress(minimumLength: 0));
        $app->get('/', static function (Context $context) use (&$started): ResponseInterface {
            return $context->body(new StreamingBody(static function () use (&$started): iterable {
                $started++;
                yield 'chunk';
            }));
        });
        foreach (['HEAD', 'head', 'GET'] as $method) {
            $response = $app->request('/', ['method' => $method, 'headers' => ['Accept-Encoding' => 'gzip']]);
            Assert::same($started, 0);
            Assert::false($response->hasHeader('ETag'));
            Assert::false($response->hasHeader('Content-Encoding'));
            if ($method === 'GET') {
                Assert::same($response->getBody()->getContents(), 'chunk');
            }
        }
        Assert::same($started, 1);
        $refused = $app->request('/', ['headers' => ['Accept-Encoding' => 'gzip, identity;q=0']]);
        Assert::same($refused->getStatusCode(), 406);
        Assert::same($started, 1); // @phpstan-ignore staticMethod.alreadyNarrowedType (The request can start the producer.)
    }

    public function testCompressionNeverSendsAnExplicitlyForbiddenIdentityRepresentation(): void
    {
        $app = new Hono();
        $app->use('*', new Compress());
        $app->get('/', static fn(Context $context): ResponseInterface => $context->text('small'));
        foreach (['gzip;q=0, identity;q=0', '*;q=0', 'br, identity;q=0'] as $header) {
            $response = $app->request('/', ['headers' => ['Accept-Encoding' => $header]]);
            Assert::same($response->getStatusCode(), 406);
            Assert::same((string) $response->getBody(), '');
            Assert::same($response->getHeaderLine('Vary'), 'Accept-Encoding');
        }
        $response = $app->request('/', ['headers' => ['Accept-Encoding' => 'gzip, identity;q=0']]);
        Assert::same($response->getHeaderLine('Content-Encoding'), 'gzip');
        Assert::same(gzdecode((string) $response->getBody()), 'small');
    }

    public function testCompressionFailureClosesItsTemporaryFileAndRestoresTheSourceCursor(): void
    {
        $opened = null;
        $streams = Double::for(StreamFactoryInterface::class);
        $streams
            ->expects('createStreamFromResource')
            ->times(1)
            ->resolves(static function (mixed ...$arguments) use (&$opened): never {
                $opened = $arguments[0];
                throw new RuntimeException('Stream factory failed');
            });
        $body = Stream::create('body');
        $body->seek(2);
        $app = new Hono();
        $app->use('*', new Compress(minimumLength: 0, streams: $streams));
        $app->get('/', static fn(Context $context): ResponseInterface => $context->body($body));
        $response = $app->request('/', ['headers' => ['Accept-Encoding' => 'gzip']]);
        Assert::same($response->getStatusCode(), 500);
        Assert::same(gettype($opened), 'resource (closed)');
        Assert::same($body->tell(), 2);
    }

    public function testCompressionPreservesPartialAndNoTransformRepresentations(): void
    {
        $app = new Hono();
        $app->use('*', new Compress(minimumLength: 0));
        $app->get('/range', static fn(Context $context): ResponseInterface => $context->text('abc', 206, [
            'Content-Range' => 'bytes 0-2/9',
        ]));
        $app->get('/fixed', static fn(Context $context): ResponseInterface => $context->text('abc', 200, [
            'Cache-Control' => 'public, no-transform',
        ]));
        foreach (['/range', '/fixed'] as $path) {
            $response = $app->request($path, ['headers' => ['Accept-Encoding' => 'gzip']]);
            Assert::false($response->hasHeader('Content-Encoding'));
            Assert::same((string) $response->getBody(), 'abc');
        }
    }

    public function testHeadCompressionMetadataNeverReadsABody(): void
    {
        $body = Double::for(StreamInterface::class);
        $body->allows('isReadable')->returns(true);
        $body->allows('isSeekable')->returns(true);
        $body->expects('read')->never();
        $app = new Hono();
        $app->use('*', new Compress());
        $app->get('/', static fn(Context $context): ResponseInterface => $context->body($body, 200, [
            'ETag' => '"original"',
            'Content-Length' => '123',
        ]));
        $response = $app->request('/', ['method' => 'HEAD', 'headers' => ['Accept-Encoding' => 'gzip, identity;q=0']]);
        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('Content-Encoding'), 'gzip');
        Assert::same($response->getHeaderLine('ETag'), 'W/"original"');
        Assert::false($response->hasHeader('Content-Length'));
    }

    public function testOptional405DoesNotReplaceIntentional404OrErrors(): void
    {
        $app = new Hono();
        $app->use('*', new MethodNotAllowed($app));
        $app->get('/item', static fn(Context $context): ResponseInterface => $context->text('not here', 404));
        $app->post('/item', static fn(Context $context): ResponseInterface => $context->text('created', 201));
        $app->all('/any', static fn(Context $context): ResponseInterface => $context->text('no', 404));
        $app->on('HEAD', '/head-only', static fn(Context $context): ResponseInterface => $context->text('unused'));
        $app->use('/error', static function (): never {
            throw new HttpException(404, 'hidden');
        });
        $app->get('/error', static fn(Context $context): ResponseInterface => $context->text('unused'));
        Assert::same($app->request('/item')->getStatusCode(), 404);
        Assert::same($app->request('/item', ['method' => 'get'])->getStatusCode(), 404);
        $response = $app->request('/item', ['method' => 'PUT']);
        Assert::same($response->getStatusCode(), 405);
        Assert::same($response->getHeaderLine('Allow'), 'GET, HEAD, POST');
        Assert::same($app->request('/any', ['method' => 'PUT'])->getStatusCode(), 404);
        Assert::same($app->request('/head-only', ['method' => 'PUT'])->getStatusCode(), 404);
        Assert::same($app->request('/error', ['method' => 'PUT'])->getStatusCode(), 404);
    }

    public function test405UsesTheApplicationsConfiguredPathLimit(): void
    {
        $app = new Hono(maxPathLength: 10_000);
        $app->use('*', new MethodNotAllowed($app));
        $path = '/' . str_repeat('a', times: 9000);
        $app->get($path, static fn(Context $context): ResponseInterface => $context->text('ok'));
        $response = $app->request($path, ['method' => 'POST']);
        Assert::same($response->getStatusCode(), 405);
        Assert::same($response->getHeaderLine('Allow'), 'GET, HEAD');
    }

    public function testTrailingSlashRedirectPreservesQueryAndNeverRedirectsUnsafeMethods(): void
    {
        $app = new Hono();
        $app->use('*', new TrailingSlash());
        $app->get('/about', static fn(Context $context): ResponseInterface => $context->text('about'));
        $response = $app->request('/about/?x=1');
        Assert::same($response->getStatusCode(), 301);
        Assert::same($response->getHeaderLine('Location'), 'http://localhost/about?x=1');
        Assert::same($app->request('/about')->getStatusCode(), 200);
        Assert::same($app->request('/about/', ['method' => 'POST'])->getStatusCode(), 404);
        Assert::same($app->request('/')->getStatusCode(), 404);
    }

    public function testAppendSlashAlwaysRedirectsBeforeEndpoint(): void
    {
        $app = new Hono();
        $app->use('*', new TrailingSlash(append: true, alwaysRedirect: true));
        $app->get('/about', static fn(Context $context): ResponseInterface => $context->text('not reached'));
        Assert::same($app->request('/about')->getStatusCode(), 301);
        Assert::same($app->request('/about/')->getStatusCode(), 404);
    }
}
