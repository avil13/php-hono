<?php

declare(strict_types=1);

namespace PhpHono\Tests\Integration;

use RuntimeException;
use Testo\Assert;
use Testo\Test;

#[Test]
final class SapiEmitterTest
{
    public function testStalledBodyIsReportedAndClosedWithoutRetryingForever(): void
    {
        // The emitter needs a fresh process with no output sent by the test runner.
        $fixture = __DIR__ . '/fixtures/stalled-body.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

        Assert::same($status, 0, implode("\n", $output));
        Assert::same($output, [RuntimeException::class, 'Response stream made no progress during emission.']);
    }
}
