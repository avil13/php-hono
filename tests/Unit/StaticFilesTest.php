<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use JMac\Testing\Double;
use PhpHono\Hono;
use PhpHono\Middleware\StaticFiles;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
final class StaticFilesTest
{
    private string $root;
    private string $outside;

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[BeforeTest]
    private function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/php-hono-static-' . bin2hex(random_bytes(8));
        $this->outside = $this->root . '-private.txt';
        mkdir($this->root);
        mkdir($this->root . '/folder');
        file_put_contents($this->root . '/hello.txt', data: 'public content');
        file_put_contents($this->outside, data: 'PRIVATE CONTENT');
        symlink($this->outside, $this->root . '/escape.txt');
        symlink($this->root . '/hello.txt', $this->root . '/inside.txt');
    }

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[AfterTest]
    private function tearDown(): void
    {
        foreach (['hello.txt', 'escape.txt', 'inside.txt'] as $file) {
            unlink($this->root . '/' . $file);
        }
        rmdir($this->root . '/folder');
        rmdir($this->root);
        unlink($this->outside);
    }

    public function testGetAndHeadServeOnlyTheConfiguredFile(): void
    {
        $app = new Hono();
        $app->use('*', new StaticFiles($this->root, '/static'));
        $response = $app->request('/static/hello.txt');
        Assert::same($response->getStatusCode(), 200);
        Assert::same((string) $response->getBody(), 'public content');
        Assert::same($response->getHeaderLine('Content-Length'), '14');
        Assert::same($response->getHeaderLine('Content-Type'), 'text/plain');
        $head = $app->request('/static/hello.txt', ['method' => 'HEAD']);
        Assert::same($head->getStatusCode(), 200);
        Assert::same((string) $head->getBody(), '');
        Assert::same($head->getHeaderLine('Content-Length'), '14');
        Assert::same($head->getHeaderLine('Last-Modified'), $response->getHeaderLine('Last-Modified'));
        Assert::same((string) $app->request('/static/inside.txt')->getBody(), 'public content');
        $response->getBody()->close();
        Assert::false($response->getBody()->isReadable());
    }

    public function testStreamFactoryFailureClosesTheOpenedFile(): void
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
        $app = new Hono();
        $app->use('*', new StaticFiles($this->root, streams: $streams));
        $response = $app->request('/hello.txt');
        Assert::same($response->getStatusCode(), 500);
        Assert::same(gettype($opened), 'resource (closed)');
        Assert::same((string) $response->getBody(), 'Internal Server Error');
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function deniedPaths(): iterable
    {
        yield 'outside symlink' => ['/static/escape.txt', 'GET', 403];
        yield 'encoded traversal' => ['/static/%2e%2e/private.txt', 'GET', 403];
        yield 'encoded slash' => ['/static/folder%2fhello.txt', 'GET', 403];
        yield 'encoded backslash' => ['/static/folder%5chello.txt', 'GET', 403];
        yield 'NUL rejected by core' => ['/static/hello.txt%00', 'GET', 400];
        yield 'directory listing' => ['/static/folder/', 'GET', 404];
        yield 'missing file' => ['/static/missing.txt', 'GET', 404];
        yield 'prefix boundary' => ['/static2/hello.txt', 'GET', 404];
        yield 'POST is not served' => ['/static/hello.txt', 'POST', 404];
    }

    #[DataProvider('deniedPaths')]
    public function testTraversalAndUnsupportedRequestsNeverExposeFiles(
        string $path,
        string $method,
        int $expectedStatus,
    ): void {
        $app = new Hono();
        $app->use('*', new StaticFiles($this->root, '/static'));
        $response = $app->request($path, ['method' => $method]);
        Assert::same($response->getStatusCode(), $expectedStatus);
        Assert::string((string) $response->getBody())->notContains('PRIVATE CONTENT');
    }
}
