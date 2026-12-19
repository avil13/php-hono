<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PhpHono\HttpException;
use PhpHono\Router\OrderedRouter;
use PhpHono\Router\RouteMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Each test describes an independent boundary of the router contract.
 * @mago-expect lint:too-many-methods
 */
final class OrderedRouterTest extends TestCase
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

        self::assertSame(
            ['global', 'dynamic', 'static', 'duplicate'],
            array_map(static fn(RouteMatch $match): mixed => ($match->handler)(), $matches),
        );
        self::assertSame([[], ['id' => 'me'], [], []], array_column($matches, 'params'));
        self::assertSame(['source' => 'dynamic'], $matches[1]->metadata);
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
        self::assertCount($params === null ? 0 : 1, $matches);
        if ($params !== null) {
            self::assertSame($params, $matches[0]->params);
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
        $this->expectException(InvalidArgumentException::class);
        $router->add('GET', $path, static fn(): null => null);
    }

    public function testStrictFalseRemovesOnlyOneTrailingSlashFromInput(): void
    {
        $strict = new OrderedRouter();
        $strict->add('GET', '/a', static fn(): null => null);
        self::assertCount(0, $strict->match('GET', '/a/'));

        $loose = new OrderedRouter(strict: false);
        $loose->add('GET', '/a', static fn(): null => null);
        self::assertCount(1, $loose->match('GET', '/a/'));
        self::assertCount(0, $loose->match('GET', '/a//'));
    }

    public function testFirstMatchFreezesRegistrationEvenWhenNothingMatches(): void
    {
        $router = new OrderedRouter();
        self::assertSame([], $router->match('GET', '/missing'));
        self::assertTrue($router->isFrozen());
        $this->expectException(LogicException::class);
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
        $this->expectException(HttpException::class);
        $router->match('GET', $path);
    }

    public function testPathLengthIsBounded(): void
    {
        $router = new OrderedRouter(pathLimit: 8);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('URI Too Long');
        $router->match('GET', '/12345678');
    }

    public function testPcreResourceFailureIsNotReportedAsMissingRoute(): void
    {
        $router = new OrderedRouter(matchLimit: 20);
        $router->add('GET', '/:value{(?:a|aa)+b}', static fn(): null => null);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Route matching failed');
        $router->match('GET', '/' . str_repeat('a', times: 100) . 'b');
    }
}
