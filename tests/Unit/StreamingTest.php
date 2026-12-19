<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use Generator;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Helper\Streaming;
use PhpHono\Hono;
use PhpHono\HonoRequest;
use PhpHono\Http\StreamingBody;
use RuntimeException;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Producer lifecycle and SSE framing have separate regression cases for the same public API.
 * @mago-expect lint:too-many-methods
 */
#[Test]
final class StreamingTest
{
    public function testMetadataAndClosingUnstartedStreamNeverInvokeProducer(): void
    {
        $started = false;
        $body = new StreamingBody(static function () use (&$started): Generator {
            $started = true;
            yield 'hello';
        });
        Assert::null($body->getSize());
        Assert::false($body->eof());
        Assert::false($body->isSeekable());
        Assert::false($body->isWritable());
        Assert::true($body->isReadable());
        Assert::same($body->tell(), 0);
        Assert::false($body->getMetadata('seekable'));
        Assert::same($body->read(0), '');
        $body->close();
        Assert::true($body->eof());
        Assert::false($body->isReadable());
        Assert::false($started);
    }

    public function testFirstReadReturnsBeforeAdvancingProducerAndCloseRunsFinally(): void
    {
        $events = [];
        $body = new StreamingBody(static function () use (&$events): Generator {
            try {
                $events[] = 'start';
                yield 'first';
                $events[] = 'second';
                yield 'second';
            } finally {
                $events[] = 'close';
            }
        });
        Assert::same($body->read(2), 'fi');
        Assert::same($body->read(8192), 'rst');
        Assert::same($events, ['start']);
        Assert::same($body->tell(), 5);
        $body->close();
        Assert::same($events, ['start', 'close']);
    }

    public function testEmptyChunksAndEndOfStream(): void
    {
        $body = new StreamingBody(static fn(): array => ['', 'a', '', 'bc']);
        Assert::same($body->read(8192), 'a');
        Assert::same($body->getContents(), 'bc');
        Assert::true($body->eof());
        Assert::same($body->tell(), 3);
        Assert::same($body->read(1), '');
    }

    public function testProducerErrorPropagatesToEmitterAndCanBeClosed(): void
    {
        $closed = false;
        $body = new StreamingBody(static function () use (&$closed): Generator {
            try {
                yield 'first';
                throw new RuntimeException('producer failed');
            } finally {
                $closed = true;
            }
        });
        Assert::same($body->read(8192), 'first');
        try {
            $body->read(8192);
            Assert::fail('Producer failure must not become a successful EOF.');
        } catch (RuntimeException $error) {
            Assert::same($error->getMessage(), 'producer failed');
        } finally {
            $body->close();
        }
        Assert::true($closed);
    }

    public function testHeadNeverStartsProducer(): void
    {
        $started = false;
        $app = new Hono();
        $app->get('/', static function (Context $context) use (&$started) {
            return Streaming::streamText($context, static function () use (&$started): Generator {
                $started = true;
                yield 'hello';
            });
        });
        $response = $app->request('/', ['method' => 'HEAD']);
        Assert::same((string) $response->getBody(), '');
        Assert::false($started);
    }

    public function testSseFramesMultilineDataAndMetadata(): void
    {
        $context = new Context(new HonoRequest(new Psr17Factory()->createServerRequest('GET', '/')));
        $response = Streaming::streamSSE($context, static fn(): array => [
            ['data' => "one\r\ntwo\rthree\n", 'event' => 'update', 'id' => '42', 'retry' => 1000],
            ['data' => ''],
        ]);
        Assert::same($response->getHeaderLine('Content-Type'), 'text/event-stream; charset=UTF-8');
        Assert::same(
            (string) $response->getBody(),
            "event: update\nid: 42\nretry: 1000\ndata: one\ndata: two\ndata: three\ndata: \n\ndata: \n\n",
        );
    }

    public function testSseRejectsMetadataLineInjection(): void
    {
        $context = new Context(new HonoRequest(new Psr17Factory()->createServerRequest('GET', '/')));
        $response = Streaming::streamSSE($context, static fn(): array => [[
            'data' => 'safe',
            'id' => "one\ndata: injected",
        ]]);
        Expect::exception(InvalidArgumentException::class);
        $response->getBody()->getContents();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidSseEvents(): iterable
    {
        yield 'retry line injection' => [['data' => 'safe', 'retry' => "0\nid: injected"]];
        yield 'retry numeric string' => [['data' => 'safe', 'retry' => '1000']];
        yield 'retry float' => [['data' => 'safe', 'retry' => 1.5]];
        yield 'retry boolean' => [['data' => 'safe', 'retry' => false]];
        yield 'retry null' => [['data' => 'safe', 'retry' => null]];
        yield 'retry negative' => [['data' => 'safe', 'retry' => -1]];
        yield 'missing data' => [[]];
        yield 'data is not text' => [['data' => ['unsafe']]];
        yield 'event is not text' => [['data' => 'safe', 'event' => 42]];
        yield 'id is not text' => [['data' => 'safe', 'id' => false]];
    }

    /** @param array<string, mixed> $event */
    #[DataProvider('invalidSseEvents')]
    public function testSseRejectsMalformedRuntimeFields(array $event): void
    {
        $context = new Context(new HonoRequest(new Psr17Factory()->createServerRequest('GET', '/')));
        // @phpstan-ignore argument.type (Malformed runtime SSE fields deliberately violate the public PHPDoc.)
        $response = Streaming::streamSSE($context, static fn(): array => [$event]);
        Expect::exception(InvalidArgumentException::class);
        $response->getBody()->getContents();
    }

    public function testHelpersRespectContextStatusAndCallerContentType(): void
    {
        $context = new Context(new HonoRequest(new Psr17Factory()->createServerRequest('GET', '/')));
        $context->status(201);
        $response = Streaming::streamText($context, static fn(): array => ['hello'], headers: [
            'content-type' => 'application/custom',
        ]);
        Assert::same($response->getStatusCode(), 201);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/custom');
    }

    public function testClosedStreamCannotBeRead(): void
    {
        $body = new StreamingBody(static fn(): array => ['hello']);
        Assert::null($body->detach());
        Expect::exception(RuntimeException::class);
        $body->read(1);
    }
}
