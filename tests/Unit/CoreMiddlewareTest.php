<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use InvalidArgumentException;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\Middleware\BodyLimit;
use PhpHono\Middleware\Cors;
use PhpHono\Middleware\Logger;
use PhpHono\Middleware\RequestId;
use PhpHono\Middleware\SecureHeaders;
use PhpHono\Middleware\Validator;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Throwable;

/**
 * Related middleware contracts are kept together for integration coverage.
 *
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class CoreMiddlewareTest
{
    public function testValidatorNormalizesQueryAndStoresTransformedData(): void
    {
        $seen = null;
        $app = new Hono();
        $app->get(
            '/',
            new Validator('query', static function (mixed $input) use (&$seen): mixed {
                $seen = $input;
                return ['normalized' => true];
            }),
            static fn(Context $c): ResponseInterface => $c->json($c->req->valid('query')),
        );
        $response = $app->request('/?tag=a&tag=b&single=x&literal.key=y');
        Assert::same($seen, ['tag' => ['a', 'b'], 'single' => 'x', 'literal.key' => 'y']);
        Assert::same((string) $response->getBody(), '{"normalized":true}');
    }

    public function testValidatorCanShortCircuitAndPreservesParsingErrors(): void
    {
        $called = false;
        $app = new Hono();
        $app->post(
            '/',
            new Validator('json', static fn(mixed $input, Context $c): ResponseInterface => $c->text('invalid', 422)),
            static function (Context $c) use (&$called): ResponseInterface {
                $called = true;
                return $c->text('unreachable');
            },
        );
        Assert::same(
            $app->request('/', [
                'method' => 'POST',
                'body' => '{}',
                'headers' => ['Content-Type' => 'application/json'],
            ])->getStatusCode(),
            422,
        );
        Assert::false($called);
        Assert::same(
            $app->request('/', [
                'method' => 'POST',
                'body' => '{',
                'headers' => ['Content-Type' => 'application/json'],
            ])->getStatusCode(),
            400,
        );
    }

    public function testBodyValidatorsRequireOneMediaType(): void
    {
        foreach (['json' => 'application/json', 'form' => 'application/x-www-form-urlencoded'] as $target => $type) {
            $app = new Hono();
            $app->post(
                '/',
                new Validator($target, static fn(mixed $value): mixed => $value),
                static fn(Context $c): ResponseInterface => $c->text('ok'),
            );
            foreach ([[$type, $type], $type . ', ' . $type] as $ambiguous) {
                Assert::same(
                    $app->request('/', [
                        'method' => 'POST',
                        'headers' => ['Content-Type' => $ambiguous],
                    ])->getStatusCode(),
                    400,
                );
            }
            Assert::same(
                $app->request('/', [
                    'method' => 'POST',
                    'body' => '{}',
                    'headers' => ['Content-Type' => $type . '; note="a,b"'],
                ])->getStatusCode(),
                200,
            );
        }
    }

    public function testValidatorUsesMediaTypeAndSupportsFormCookieParamAndHeader(): void
    {
        $app = new Hono();
        $identity = static fn(mixed $input): mixed => $input;
        $app->post(
            '/:id',
            new Validator('json', $identity),
            new Validator('form', $identity),
            new Validator('cookie', $identity),
            new Validator('param', $identity),
            new Validator('header', $identity),
            static fn(Context $c): ResponseInterface => $c->json([
                'json' => $c->req->valid('json'),
                'form' => $c->req->valid('form'),
                'cookie' => $c->req->valid('cookie'),
                'param' => $c->req->valid('param'),
                'header' => $c->req->valid('header'),
            ]),
        );
        $response = $app->request('/42', [
            'method' => 'POST',
            'body' => 'a=1&a=2',
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => 'name=Alice%20B'],
        ]);
        Assert::string((string) $response->getBody())->contains('"json":[]');
        Assert::string((string) $response->getBody())->contains('"form":{"a":["1","2"]}');
        Assert::string((string) $response->getBody())->contains('"cookie":{"name":"Alice B"}');
        Assert::string((string) $response->getBody())->contains('"param":{"id":"42"}');
        Assert::string((string) $response->getBody())->contains('"content-type":"application/x-www-form-urlencoded"');
    }

    public function testBodyLimitMeasuresActualBodyAndCannotRaiseApplicationLimit(): void
    {
        $app = new Hono(maxBodySize: 3);
        $app->use('*', new BodyLimit(100));
        $app->post('/', static fn(Context $c): ResponseInterface => $c->text('ignored body'));
        foreach ([[], ['Content-Length' => '1'], ['Content-Length' => '999999999999999999999999999']] as $headers) {
            Assert::same(
                $app->request('/', ['method' => 'POST', 'body' => 'four', 'headers' => $headers])->getStatusCode(),
                413,
            );
        }
        Assert::same($app->request('/', ['method' => 'POST', 'body' => '123'])->getStatusCode(), 200);
        Assert::same(
            $app->request('/', ['method' => 'POST', 'headers' => ['Content-Length' => '3,3']])->getStatusCode(),
            400,
        );
    }

    public function testBodyLimitCustomErrorAndZeroLimit(): void
    {
        $app = new Hono();
        $app->use('*', new BodyLimit(0, static fn(Context $c): ResponseInterface => $c->json([
            'tooLarge' => true,
        ], 413)));
        $app->post('/', static fn(Context $c): ResponseInterface => $c->text($c->req->text()));
        Assert::same($app->request('/', ['method' => 'POST'])->getStatusCode(), 200);
        $response = $app->request('/', ['method' => 'POST', 'body' => '1']);
        Assert::same($response->getStatusCode(), 413);
        Assert::same((string) $response->getBody(), '{"tooLarge":true}');
    }

    public function testCorsPreflightUsesConfiguredPolicyAndDoesNotRunRoute(): void
    {
        $app = new Hono();
        $app->use(
            '*',
            new Cors(origin: ['https://client.test'], credentials: true, exposeHeaders: ['X-Result'], maxAge: 600),
        );
        $app->options('/', static fn(Context $c): ResponseInterface => $c->text('ordinary options'));
        $response = $app->request('/', [
            'method' => 'OPTIONS',
            'headers' => [
                'Origin' => 'https://client.test',
                'Access-Control-Request-Method' => 'QUERY',
                'Access-Control-Request-Headers' => 'X-Token, Content-Type',
            ],
        ]);
        Assert::same($response->getStatusCode(), 204);
        Assert::same((string) $response->getBody(), '');
        Assert::false($response->hasHeader('Content-Type'));
        Assert::false($response->hasHeader('Content-Length'));
        Assert::same($response->getHeaderLine('Access-Control-Allow-Origin'), 'https://client.test');
        Assert::same($response->getHeaderLine('Access-Control-Allow-Credentials'), 'true');
        Assert::string($response->getHeaderLine('Access-Control-Allow-Methods'))->contains('QUERY');
        Assert::same($response->getHeaderLine('Access-Control-Allow-Headers'), 'X-Token,Content-Type');
        Assert::same($response->getHeaderLine('Vary'), 'Origin, Access-Control-Request-Headers');
        Assert::same($response->getHeaderLine('Access-Control-Max-Age'), '600');
        Assert::same(
            $app->request('/', [
                'method' => 'options',
                'headers' => ['Origin' => 'https://client.test', 'Access-Control-Request-Method' => 'GET'],
            ])->getStatusCode(),
            204,
        );
        Assert::same((string) $app->request('/', ['method' => 'OPTIONS'])->getBody(), 'ordinary options');
    }

    public function testCorsAppliesOnErrorsAndReplacesConflictingEndpointPolicy(): void
    {
        $app = new Hono();
        $app->use('*', new Cors(origin: 'https://client.test'));
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text('ok', 200, [
            'Vary' => 'Accept-Encoding, origin',
            'Set-Cookie' => ['a=1', 'b=2'],
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Credentials' => 'true',
        ]));
        $app->get('/error', static function (): never {
            throw new RuntimeException('private');
        });
        $allowed = $app->request('/', ['headers' => ['Origin' => 'https://client.test']]);
        Assert::same($allowed->getHeaderLine('Vary'), 'Accept-Encoding, origin');
        Assert::same($allowed->getHeader('Set-Cookie'), ['a=1', 'b=2']);
        Assert::false($allowed->hasHeader('Access-Control-Allow-Credentials'));
        Assert::false($app->request('/', ['headers' => ['Origin' => 'https://other.test']])->hasHeader(
            'Access-Control-Allow-Origin',
        ));
        Assert::false($app->request('/')->hasHeader('Access-Control-Allow-Origin'));
        $error = $app->request('/error', ['headers' => ['Origin' => 'https://client.test']]);
        Assert::same($error->getStatusCode(), 500);
        Assert::same($error->getHeaderLine('Access-Control-Allow-Origin'), 'https://client.test');
    }

    public function testCorsRejectsWildcardCredentials(): void
    {
        Expect::exception(InvalidArgumentException::class);
        new Cors(credentials: true);
    }

    public function testCorsDynamicOriginAndInvalidRequestedHeader(): void
    {
        $app = new Hono();
        $app->use('*', new Cors(origin: static fn(string $origin, Context $c): ?string => $c->req->path() === '/'
            ? $origin
            : null));
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text('ok'));
        Assert::same(
            $app->request('/', ['headers' => ['Origin' => 'https://client.test']])->getHeaderLine(
                'Access-Control-Allow-Origin',
            ),
            'https://client.test',
        );
        Assert::same(
            $app->request('/', [
                'method' => 'OPTIONS',
                'headers' => [
                    'Origin' => 'https://client.test',
                    'Access-Control-Request-Method' => 'GET',
                    'Access-Control-Request-Headers' => 'Invalid Name',
                ],
            ])->getStatusCode(),
            400,
        );
    }

    public function testSecureHeadersDefaultsOverridesAndErrorResponses(): void
    {
        $app = new Hono();
        $app->use('*', new SecureHeaders([
            'Content-Security-Policy' => "default-src 'self'",
            'X-Frame-Options' => null,
        ]));
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text('ok', 200, [
            'X-Powered-By' => 'PHP',
            'Set-Cookie' => ['a=1', 'b=2'],
        ]));
        $response = $app->request('/');
        Assert::same($response->getHeaderLine('X-Content-Type-Options'), 'nosniff');
        Assert::same($response->getHeaderLine('Content-Security-Policy'), "default-src 'self'");
        Assert::false($response->hasHeader('X-Frame-Options'));
        Assert::false($response->hasHeader('X-Powered-By'));
        Assert::same($response->getHeader('Set-Cookie'), ['a=1', 'b=2']);
        Assert::same($app->request('/missing')->getHeaderLine('Referrer-Policy'), 'no-referrer');
    }

    public function testRequestIdValidatesAndIsolatesRequestValues(): void
    {
        $app = new Hono();
        $app->use('*', new RequestId());
        $app->get('/', static fn(Context $c): ResponseInterface => $c->json($c->get('requestId')));
        $valid = $app->request('/', ['headers' => ['X-Request-Id' => 'abc_123-xyz=']]);
        Assert::same($valid->getHeaderLine('X-Request-Id'), 'abc_123-xyz=');
        Assert::same((string) $valid->getBody(), '"abc_123-xyz="');
        $ids = [];
        foreach (['unsafe value', str_repeat('a', times: 256), ''] as $incoming) {
            $response = $app->request('/', ['headers' => ['X-Request-Id' => $incoming]]);
            $id = $response->getHeaderLine('X-Request-Id');
            Assert::string($id)->matchesRegex('/^[a-f0-9]{32}$/D');
            Assert::same((string) $response->getBody(), '"' . $id . '"');
            $ids[] = $id;
        }
        Assert::count(array_unique($ids), 3);
    }

    public function testLoggerRecordsResponseWithoutQueryAndSurvivesBrokenSinks(): void
    {
        $entries = [];
        $app = new Hono();
        $app->use(
            '*',
            new RequestId(),
            new Logger(static function (array $entry) use (&$entries): void {
                $entries[] = $entry;
            }),
        );
        $app->get('/error', static function (): never {
            throw new RuntimeException('private');
        });
        $response = $app->request('/missing?token=secret', ['headers' => [
            'X-Request-Id' => 'trace-id',
            'Authorization' => 'Bearer private',
        ]]);
        Assert::same($response->getStatusCode(), 404);
        Assert::same($entries[0]['method'], 'GET');
        Assert::same($entries[0]['path'], '/missing');
        Assert::same($entries[0]['status'], 404);
        Assert::same($entries[0]['requestId'], 'trace-id');
        Assert::numeric($entries[0]['durationMs'])->greaterThanOrEqual(0.0);
        Assert::count($entries[0], 5);
        $app->request('/error');
        Assert::same($entries[1]['status'], 500);

        $failures = 0;
        $broken = new Hono();
        $broken->use(
            '*',
            new Logger(static function (array $entry): never {
                throw new RuntimeException('sink failed');
            }, static function (Throwable $error) use (&$failures): never {
                ++$failures;
                throw new RuntimeException('diagnostic failed', previous: $error);
            }),
        );
        $broken->get('/', static fn(Context $c): ResponseInterface => $c->text('unaffected'));
        Assert::same((string) $broken->request('/')->getBody(), 'unaffected');
        Assert::same($failures, 1);
    }
}
