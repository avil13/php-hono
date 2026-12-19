<?php

declare(strict_types=1);

namespace PhpHono\Tests\Integration;

use LogicException;
use PhpHono\Adapter\FrankenPhpWorker;
use PhpHono\Adapter\Sapi;
use PhpHono\Hono;
use PhpHono\HttpException;
use RuntimeException;
use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * SAPI input boundaries and HTTP emission share the isolated server fixture.
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class RuntimeTest
{
    /** @var array{array<array-key, mixed>, array<array-key, mixed>, array<array-key, mixed>, array<array-key, mixed>} */
    private array $requestGlobals;

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[BeforeTest]
    private function saveRequestGlobals(): void
    {
        $this->requestGlobals = [$_SERVER, $_GET, $_POST, $_FILES];
    }

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[AfterTest]
    private function restoreRequestGlobals(): void
    {
        [$_SERVER, $_GET, $_POST, $_FILES] = $this->requestGlobals;
    }

    public function testSapiPreservesRawTargetAndDoesNotTrustForwardedSchemeOrAddress(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/a%2Fb?x=one+two&x=three',
            'SERVER_NAME' => 'example.test',
            'SERVER_PORT' => '80',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1',
        ];
        $_GET = ['x' => 'three'];
        $request = Sapi::request();
        Assert::same($request->getRequestTarget(), '/a%2Fb?x=one+two&x=three');
        Assert::same($request->getUri()->getScheme(), 'http');
        Assert::same($request->getServerParams()['REMOTE_ADDR'], '127.0.0.1');
    }

    public function testMalformedRawPathFailsBeforePsrNormalization(): void
    {
        $_SERVER['REQUEST_URI'] = '/%GG';
        Expect::exception(HttpException::class);
        Sapi::request();
    }

    public function testPhpMultipartFieldsAndNoFileAreMarkedAsParsed(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/upload',
            'CONTENT_TYPE' => 'multipart/form-data; boundary=example',
        ];
        $_POST = ['field' => 'value'];
        $_FILES = ['file' => [
            'name' => '',
            'type' => '',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]];
        $request = Sapi::request();
        Assert::true($request->getAttribute('php_hono.multipart_parsed'));
        Assert::same($request->getParsedBody(), ['field' => 'value']);
        $file = $request->getUploadedFiles()['file'];
        Assert::instanceOf($file, \Psr\Http\Message\UploadedFileInterface::class);
        Assert::same($file->getError(), UPLOAD_ERR_NO_FILE);
    }

    public function testUploadSizeErrorsAre413(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/upload'];
        $_FILES = ['file' => [
            'name' => '',
            'type' => '',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_INI_SIZE,
            'size' => 0,
        ]];
        try {
            Sapi::request();
            Assert::fail('Failed uploads must not silently look like empty input.');
        } catch (HttpException $error) {
            Assert::same($error->status, 413);
        }
    }

    public function testPostLimitRejectsPhpDiscardedInput(): void
    {
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));
        Assert::numeric($limit)->greaterThan(0, 'The runtime test configuration needs a positive post_max_size.');
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/', 'CONTENT_LENGTH' => (string) ($limit + 1)];
        try {
            Sapi::request();
            Assert::fail('PHP post_max_size overflow must return 413.');
        } catch (HttpException $error) {
            Assert::same($error->status, 413);
        }
    }

    public function testWorkerFailsClearlyOutsideFrankenPhp(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            throw new SkipTest('This guard is specific to non-FrankenPHP runtimes.');
        }
        Expect::exception(RuntimeException::class);
        FrankenPhpWorker::run(new Hono());
    }

    public function testHttpFirstChunkIsDeliveredBeforeProducerContinues(): void
    {
        $server = $this->server();
        $socket = $server->connect('/stream');
        try {
            $received = '';
            while (!str_contains($received, 'first')) {
                $chunk = fread($socket, length: 1);
                Assert::true($chunk !== false);
                Assert::notSame($chunk, '', 'Response must flush before the producer resumes.');
                $received .= $chunk;
            }
            Assert::false(file_exists($server->directory . '/closed'));
            file_put_contents($server->directory . '/continue', data: 'yes');
            Assert::same(stream_get_contents($socket), 'second');
            Assert::true(file_exists($server->directory . '/closed'));
        } finally {
            fclose($socket);
            $server->close();
        }
    }

    public function testHttpHeadAnd204SuppressProducerAndCookiesRemainSeparate(): void
    {
        $server = $this->server();
        try {
            Assert::string($server->request('/head', 'HEAD'))->endsWith("\r\n\r\n");
            $noContent = $server->request('/no-body');
            Assert::string($noContent)->endsWith("\r\n\r\n");
            Assert::string($noContent)->notContains('Content-Length:');
            $reset = $server->request('/reset-content');
            Assert::string($reset)->contains('Content-Length: 0');
            Assert::string($reset)->endsWith("\r\n\r\n");
            Assert::false(file_exists($server->directory . '/started'));
            $response = $server->request('/cookies');
            Assert::string($response)->contains("Set-Cookie: a=1; Path=/\r\nSet-Cookie: b=2; Path=/");
            Assert::string($response)->endsWith('ok');
        } finally {
            $server->close();
        }
    }

    public function testHttpProducerFailureClosesBodyWithoutASecondResponse(): void
    {
        $server = $this->server();
        try {
            $response = $server->request('/failure');
            Assert::string($response)->startsWith('HTTP/1.1 200');
            Assert::string($response)->endsWith('first');
            Assert::string($response)->notContains('Secret');
            Assert::true(file_exists($server->directory . '/failed-closed'));
            Assert::same(file_get_contents($server->directory . '/error'), RuntimeException::class);
        } finally {
            $server->close();
        }
    }

    public function testHeadersAlreadySentAreReportedWithoutEmittingAnotherResponse(): void
    {
        $server = $this->server();
        try {
            $response = $server->request('/already-sent');
            Assert::string($response)->endsWith('prefix');
            Assert::string($response)->notContains('must not be emitted');
            Assert::same(file_get_contents($server->directory . '/error'), LogicException::class);
        } finally {
            $server->close();
        }
    }

    private function server(): RuntimeServer
    {
        if (str_contains(basename(PHP_BINARY), 'frankenphp')) {
            throw new SkipTest('FrankenPHP php-cli does not support PHP CLI server flags; run with regular PHP CLI.');
        }
        return new RuntimeServer();
    }
}
