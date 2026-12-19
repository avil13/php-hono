<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use Nyholm\Psr7\Stream;
use PhpHono\HttpException;
use PhpHono\Internal\BodyStore;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class BodyStoreTest
{
    public function testNonSeekableSourceIsReadOnceAndReplayIsIndependent(): void
    {
        $source = self::nonSeekable('hello world');
        $store = new BodyStore($source);
        Assert::false($source->isSeekable());
        Assert::string($store->bytes())->same('hello world');
        $source->close();

        $replay = $store->replay();
        Assert::true($store->owns($replay));
        Assert::same($replay->read(5), 'hello');
        Assert::string($store->bytes())->same('hello world');
        Assert::same($replay->getContents(), ' world');
        $replay->rewind();
        Assert::same((string) $replay, 'hello world');
    }

    public function testOversizedSourceStopsAfterLimitPlusOneAndCannotBeRetried(): void
    {
        $source = self::nonSeekable('1234567890');
        $store = new BodyStore($source, 4);

        try {
            $store->bytes();
            Assert::fail('Oversized body was accepted');
        } catch (HttpException $exception) {
            Assert::same($exception->status, 413);
        }

        Assert::same($source->getContents(), '67890');
        Expect::exception(HttpException::class);
        $store->bytes(100);
    }

    public function testLowerLimitAlsoChecksCachedBytes(): void
    {
        $store = new BodyStore(Stream::create('12345'));
        Assert::same($store->bytes(), '12345');
        Expect::exception(HttpException::class);
        $store->bytes(4);
    }

    public function testEmptyBodyIsAllowedAtZeroLimit(): void
    {
        $store = new BodyStore(Stream::create(''), 0);
        Assert::same($store->bytes(), '');
        Assert::same((string) $store->replay(), '');
    }

    public function testReplayCannotChangeCachedBytes(): void
    {
        $store = new BodyStore(Stream::create('original'));
        $replay = $store->replay();
        Assert::false($replay->isWritable());

        try {
            $replay->write('changed');
            Assert::fail('Replay stream was writable');
        } catch (RuntimeException) {
            Assert::string($store->bytes())->same('original');
        }

        Assert::null($replay->detach());
        Assert::null($replay->getSize());
        Assert::false($replay->isReadable());
        Assert::same((string) $replay, '');
        Assert::string($store->bytes())->same('original');
    }

    public function testReplaySupportsRelativeSeekingAndEndOfStream(): void
    {
        $replay = new BodyStore(Stream::create('abcdef'))->replay();
        $replay->seek(-2, SEEK_END);
        Assert::same($replay->tell(), 4);
        Assert::same($replay->read(1), 'e');
        Assert::false($replay->eof());
        $replay->seek(-3, SEEK_CUR);
        Assert::same($replay->getContents(), 'cdef');
        Assert::true($replay->eof());
        Expect::exception(RuntimeException::class);
        $replay->seek(-1);
    }

    public static function nonSeekable(string $contents): StreamInterface
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('Cannot create an in-memory test stream');
        }

        fwrite($pair[1], $contents);
        fclose($pair[1]);

        return Stream::create($pair[0]);
    }
}
