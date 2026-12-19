<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PhpHono\HttpException;
use PhpHono\Router\OrderedRouter;
use PhpHono\Router\RouteMatch;
use RuntimeException;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Each test describes an independent boundary of the router contract.
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class OrderedRouterTest
{
    public function testAllMatchingHandlersKeepRegistrationOrderAndTheirOwnParameters(): void
    {
        $router = new OrderedRouter();
        $router->add('ALL', '*', static fn(): string => 'global');
        $router->add('GET', '/users/:id', static fn(): string => 'dynamic', ['source' => 'dynamic']);
        $router->add('POST', '/users/me', static fn(): string => 'wrong method');
        $router->add('GET', '/users/me', static fn(): string => 'static');
        $router->add('GET', '/users/me', static fn(): string => 'duplicate');

        $matches = $router->match('GET', '/users/me');

        Assert::same(array_map(static fn(RouteMatch $match): mixed => ($match->handler)(), $matches), [
            'global',
            'dynamic',
            'static',
            'duplicate',
        ]);
        Assert::same(array_column($matches, 'params'), [[], ['id' => 'me'], [], []]);
        Assert::same($matches[1]->metadata, ['source' => 'dynamic']);
    }

    /** @return iterable<string, array{string, string, ?array<string, string>}> */
    public static function paths(): iterable
    {
        yield 'optional absent' => ['/hello/:name?', '/hello', []];
        yield 'optional present' => ['/hello/:name?', '/hello/Ada', ['name' => 'Ada']];
        yield 'optional empty segment' => ['/hello/:name?', '/hello/', null];
        yield 'root optional absent' => ['/:name?', '/', []];
        yield 'root optional present' => ['/:name?', '/Ada', ['name' => 'Ada']];
        yield 'wildcard base' => ['/api/*', '/api', []];
        yield 'wildcard slash' => ['/api/*', '/api/', []];
        yield 'wildcard nested' => ['/api/*', '/api/a/b', []];
        yield 'wildcard boundary' => ['/api/*', '/api2', null];
        yield 'global root' => ['/*', '/', []];
        yield 'case sensitive' => ['/about', '/About', null];
        yield 'regex digits' => ['/orders/:id{[0-9]{2,4}}', '/orders/123', ['id' => '123']];
        yield 'regex rejects' => ['/orders/:id{[0-9]+}', '/orders/abc', null];
        yield 'regex noncapturing alternatives' => [
            '/items/:kind{(?:book|film)}',
            '/items/book',
            ['kind' => 'book'],
        ];
        yield 'encoded slash remains segment' => ['/files/:name', '/files/a%2Fb', ['name' => 'a/b']];
        yield 'single decode' => ['/files/:name', '/files/a%252Fb', ['name' => 'a%2Fb']];
        yield 'unicode decode' => ['/files/:name', '/files/%D1%82%D0%B5%D1%81%D1%82', ['name' => 'тест']];
        yield 'duplicate parameter keeps first' => ['/:id/:id', '/first/second', ['id' => 'first']];
    }

    /** @param array<string, string>|null $params */
    #[DataProvider('paths')]
    public function testSupportedPatterns(string $pattern, string $path, ?array $params): void
    {
        $router = new OrderedRouter();
        $router->add('GET', $pattern, static fn(): null => null);
        $matches = $router->match('GET', $path);
        Assert::count($matches, $params === null ? 0 : 1);
        if ($params !== null) {
            Assert::same($matches[0]->params, $params);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedPatterns(): iterable
    {
        foreach ([
            'relative',
            '/a/*/b',
            '/assets*',
            '/:a?/:b?',
            '/:a?/b',
            '/:id{(a)}',
            '/:id{(?=a)a}',
            '/:id{(a)\\1}',
            '/:id{.+}',
            '/:id{[^a]+}',
            '/:id{[z-a]}',
            '/:id{a/b}',
            '/:id{a{no}}',
            '/:id{(?:a}',
            '/foo-:id',
            '/x?query',
            '/:id{\\p{L}+}',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('unsupportedPatterns')]
    public function testUnsupportedPatternsFailAtRegistration(string $path): void
    {
        $router = new OrderedRouter();
        Expect::exception(InvalidArgumentException::class);
        $router->add('GET', $path, static fn(): null => null);
    }

    public function testStrictFalseRemovesOnlyOneTrailingSlashFromInput(): void
    {
        $strict = new OrderedRouter();
        $strict->add('GET', '/a', static fn(): null => null);
        Assert::count($strict->match('GET', '/a/'), 0);

        $loose = new OrderedRouter(strict: false);
        $loose->add('GET', '/a', static fn(): null => null);
        Assert::count($loose->match('GET', '/a/'), 1);
        Assert::count($loose->match('GET', '/a//'), 0);
    }

    public function testFirstMatchFreezesRegistrationEvenWhenNothingMatches(): void
    {
        $router = new OrderedRouter();
        Assert::same($router->match('GET', '/missing'), []);
        Assert::true($router->isFrozen());
        Expect::exception(LogicException::class);
        $router->add('GET', '/later', static fn(): null => null);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedPaths(): iterable
    {
        yield 'invalid escape' => ['/bad%xx'];
        yield 'truncated escape' => ['/bad%2'];
        yield 'invalid UTF-8' => ['/bad%FF'];
        yield 'encoded NUL' => ['/bad%00'];
    }

    #[DataProvider('malformedPaths')]
    public function testMalformedPathIsBadRequest(string $path): void
    {
        $router = new OrderedRouter();
        Expect::exception(HttpException::class);
        $router->match('GET', $path);
    }

    public function testPathLengthIsBounded(): void
    {
        $router = new OrderedRouter(pathLimit: 8);
        Expect::exception(HttpException::class)->withMessageContaining('URI Too Long');
        $router->match('GET', '/12345678');
    }

    public function testPcreResourceFailureIsNotReportedAsMissingRoute(): void
    {
        $router = new OrderedRouter(matchLimit: 20);
        $router->add('GET', '/:value{(?:a|aa)+b}', static fn(): null => null);
        Expect::exception(RuntimeException::class)->withMessageContaining('Route matching failed');
        $router->match('GET', '/' . str_repeat('a', times: 100) . 'b');
    }
}
