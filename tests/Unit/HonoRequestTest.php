<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PhpHono\HonoRequest;
use PhpHono\HttpException;
use PhpHono\Internal\BodyStore;
use stdClass;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Each public request read helper and forwarded-view contract has an independent case.
 *
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class HonoRequestTest
{
    public function testQueriesPreserveRepeatedNamesEmptyValuesAndLiteralKeys(): void
    {
        $request = new HonoRequest(new ServerRequest(
            'GET',
            'http://localhost/search?tag=php&tag=http&q=&flag&user.name=Ann&user+name=Ada&tag%5B%5D=x&=empty-name',
        ));

        Assert::same($request->query('tag'), 'php');
        Assert::same($request->queries('tag'), ['php', 'http']);
        Assert::same($request->query('q'), '');
        Assert::same($request->query('flag'), '');
        Assert::null($request->query('missing'));
        Assert::same($request->query('user.name'), 'Ann');
        Assert::same($request->query('user name'), 'Ada');
        Assert::same($request->query('tag[]'), 'x');
        Assert::same($request->query(''), 'empty-name');
    }

    #[DataProvider('invalidTargets')]
    public function testMalformedTargetIsRejectedBeforeReadingQuery(string $target): void
    {
        $raw = new ServerRequest('GET', 'http://localhost/')->withRequestTarget($target);
        Expect::exception(HttpException::class);
        new HonoRequest($raw);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTargets(): iterable
    {
        yield 'broken path escape' => ['/broken%'];
        yield 'broken query escape' => ['/search?q=%G0'];
        yield 'invalid path utf8' => ['/%FF'];
        yield 'invalid query utf8' => ['/search?q=%C0%AF'];
    }

    public function testPathAndAlreadyDecodedParametersAreNotDecodedAgain(): void
    {
        $request = new HonoRequest(new ServerRequest('GET', 'http://localhost/files/a%2Fb'), ['id' => 'a/b']);
        Assert::same($request->path(), '/files/a%2Fb');
        Assert::same($request->param('id'), 'a/b');
        $request->setParams(['id' => '%2F']);
        Assert::same($request->param('id'), '%2F');
        Assert::null($request->param('other'));
    }

    public function testHeaderLookupIsCaseInsensitiveAndPreservesEmptyHeader(): void
    {
        $request = new HonoRequest(new ServerRequest('HEAD', '/', ['X-Test' => ['one', 'two'], 'X-Empty' => '']));
        Assert::same($request->method(), 'HEAD');
        Assert::same($request->header('x-test'), 'one, two');
        Assert::same($request->header('X-Empty'), '');
        Assert::null($request->header('Missing'));
        Assert::same($request->header(), ['x-test' => 'one, two', 'x-empty' => '']);
    }

    public function testNonSeekableJsonAndBridgeReplayShareBodyBytes(): void
    {
        $body = '{"name":"Ada","big":' . PHP_INT_MAX . '0}';
        $raw = new ServerRequest('POST', '/')->withBody(BodyStoreTest::nonSeekable($body));
        $request = new HonoRequest($raw);
        $data = $request->json();
        Assert::instanceOf($data, stdClass::class);
        Assert::same($data->name, 'Ada');
        Assert::same($data->big, PHP_INT_MAX . '0');

        $prepared = $raw->withBody($request->bodyStore()->replay());
        Assert::same($prepared->getBody()->read(7), '{"name"');
        $forwarded = $request->withRaw($prepared->withAttribute('identity', 42));
        Assert::same($forwarded->text(), $body);
        Assert::same($forwarded->raw()->getAttribute('identity'), 42);
        Assert::same($forwarded->json(), $data);
    }

    public function testInvalidJsonProduces400(): void
    {
        $request = new HonoRequest(new ServerRequest('POST', '/', [], '{'));

        try {
            $request->json();
            Assert::fail('Malformed JSON was accepted');
        } catch (HttpException $exception) {
            Assert::same($exception->status, 400);
        }
    }

    public function testUrlencodedFormPreservesNamesAndAppliesAllPolicy(): void
    {
        $request = new HonoRequest(
            new ServerRequest(
                'POST',
                '/',
                ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                'tag=php&tag=http&list%5B%5D=a&list%5B%5D=b&single=x&user.name=Ada+Lovelace',
            ),
        );

        Assert::same($request->parseBody(), [
            'tag' => 'http',
            'list[]' => ['a', 'b'],
            'single' => 'x',
            'user.name' => 'Ada Lovelace',
        ]);
        Assert::same($request->parseBody(true)['tag'], ['php', 'http']);
        Assert::same($request->parseBody(true)['single'], 'x');
    }

    public function testMultipartNeedsExplicitParserMarkerEvenWhenEmpty(): void
    {
        $raw = new ServerRequest('POST', '/', ['Content-Type' => 'multipart/form-data; boundary=test']);
        $request = new HonoRequest($raw->withAttribute('php_hono.multipart_parsed', true));
        Assert::same($request->parseBody(), []);
        Expect::exception(HttpException::class);
        new HonoRequest($raw)->parseBody();
    }

    public function testMultipartAllOptionIsExplicitlyUnsupported(): void
    {
        $raw = new ServerRequest('POST', '/', ['Content-Type' => 'multipart/form-data']);
        $request = new HonoRequest($raw->withParsedBody(['name' => 'Ada'])->withAttribute(
            'php_hono.multipart_parsed',
            true,
        ));
        Assert::same($request->parseBody(), ['name' => 'Ada']);
        Expect::exception(InvalidArgumentException::class);
        $request->parseBody(true);
    }

    public function testBodyReplacementInvalidatesDerivedDataAndKeepsOriginalView(): void
    {
        $raw = new ServerRequest('POST', '/', ['Content-Type' => 'application/json'], '{"name":"Ada"}');
        $request = new HonoRequest($raw);
        $request->setValidated('json', ['name' => 'Ada']);
        $original = $request->json();
        $modified = $request->withRaw($raw->withBody(Stream::create('{"name":"Grace"}')));
        $replacement = $modified->json();
        Assert::instanceOf($replacement, stdClass::class);
        Assert::same($replacement->name, 'Grace');
        Assert::same($request->json(), $original);
        Assert::same($request->valid('json'), ['name' => 'Ada']);
        Expect::exception(LogicException::class);
        $modified->valid('json');
    }

    public function testContentTypeAndParsedBodyChangesInvalidateFormCache(): void
    {
        $raw = new ServerRequest('POST', '/', ['Content-Type' => 'application/x-www-form-urlencoded'], 'name=Ada');
        $request = new HonoRequest($raw);
        Assert::same($request->parseBody(), ['name' => 'Ada']);
        $modified = $request->withRaw(
            $raw
                ->withHeader('Content-Type', 'multipart/form-data')
                ->withParsedBody(['name' => 'Grace'])
                ->withAttribute('php_hono.multipart_parsed', true),
        );
        Assert::same($modified->parseBody(), ['name' => 'Grace']);
    }

    public function testReplacementBodyInheritsLoweredLimit(): void
    {
        $raw = new ServerRequest('POST', '/', [], '123');
        $request = new HonoRequest($raw, bodyStore: new BodyStore($raw->getBody(), 100));
        Assert::same($request->bodyStore()->bytes(4), '123');
        $modified = $request->withRaw($raw->withBody(Stream::create('12345')));
        Expect::exception(HttpException::class);
        $modified->text();
    }

    public function testValidationDistinguishesMissingFromValidatedNull(): void
    {
        $request = new HonoRequest(new ServerRequest('GET', '/'));
        $request->setValidated('json', null);
        Assert::null($request->valid('json'));
        Expect::exception(LogicException::class);
        $request->valid('form');
    }

    public function testForwardedHeadersInvalidateRelatedValidatedValuesOnly(): void
    {
        $raw = new ServerRequest('POST', '/', ['Cookie' => 'session=old', 'Content-Type' => 'application/json']);
        $request = new HonoRequest($raw);
        foreach (['header', 'cookie', 'json', 'form', 'param'] as $target) {
            $request->setValidated($target, 'old');
        }
        $forwarded = $request->withRaw($raw->withHeader('Cookie', 'session=new')->withHeader(
            'Content-Type',
            'text/plain',
        ));
        Assert::same($forwarded->valid('param'), 'old');
        foreach (['header', 'cookie', 'json', 'form'] as $target) {
            Assert::same($request->valid($target), 'old');
            try {
                $forwarded->valid($target);
                Assert::fail('Forwarded data must be validated again.');
            } catch (LogicException $error) {
                Assert::string($error->getMessage())->contains($target);
            }
        }
    }
}
