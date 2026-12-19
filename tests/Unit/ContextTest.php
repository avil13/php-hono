<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use Closure;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\HonoRequest;
use PhpHono\Tests\Fixtures\Identity;
use PhpHono\Tests\Fixtures\User;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;
use Throwable;

#[Test]
final class ContextTest
{
    public function testPreparedCookiesAppliedOnlyOnceAndHeaderRemovalPersists(): void
    {
        $c = $this->context();
        $c->header('X-Test', 'pending');
        $c->header('Set-Cookie', 'a=1');
        $response = $c->text('ok', 201, ['X-Test' => 'explicit', 'Set-Cookie' => ['b=2']]);
        Assert::null($c->response());
        $c->setResponse($response);
        Assert::same($c->response()?->getHeader('Set-Cookie'), ['a=1', 'b=2']);
        Assert::same($c->response()->getHeaderLine('X-Test'), 'explicit');
        $c->header('Set-Cookie', null);
        $c->setResponse($c->text('new'));
        Assert::false($c->response()?->hasHeader('Set-Cookie'));
    }

    public function testTypedExtensionIdentityAndReplacement(): void
    {
        $c = $this->context();
        $one = new stdClass();
        $two = new stdClass();
        $c->set(stdClass::class, $one);
        Assert::same($c->extension(stdClass::class), $one);
        $c->set(stdClass::class, $two);
        Assert::same($c->extension(stdClass::class), $two);
        $c->set(stdClass::class, null);
        Assert::true($c->has(stdClass::class));
        Assert::null($c->get(stdClass::class));
        Expect::exception(LogicException::class);
        $c->extension(stdClass::class);
    }

    #[DataProvider('invalidExtensions')]
    public function testExtensionRequiresAnExplicitExactKeyAndMatchingObject(?string $key, mixed $value): void
    {
        $context = $this->context();
        if ($key !== null) {
            $context->set($key, $value);
            Assert::true($context->has($key));
            Assert::same($context->get($key), $value);
        }
        Expect::exception(LogicException::class);
        $context->extension(Identity::class);
    }

    /** @return iterable<string, array{?string, mixed}> */
    public static function invalidExtensions(): iterable
    {
        yield 'missing' => [null, null];
        yield 'explicit null' => [Identity::class, null];
        yield 'scalar identity' => [Identity::class, 'user'];
        yield 'wrong object' => [Identity::class, new stdClass()];
        yield 'case is exact' => [strtolower(Identity::class), new User('alice')];
        yield 'interface is not auto registered' => [User::class, new User('alice')];
    }

    public function testInterfaceExtensionReturnsTheSameReadonlyReferenceWithoutConstruction(): void
    {
        $constructions = 0;
        $state = new stdClass();
        $state->value = 'first';
        $identity = new class($state, static function () use (&$constructions): void {
            ++$constructions;
        }) implements Identity {
            /** @param Closure(): void $onConstruction */
            public function __construct(
                public readonly stdClass $state,
                Closure $onConstruction,
            ) {
                $onConstruction();
            }

            public function name(): string
            {
                return 'alice';
            }
        };
        $context = $this->context();
        $context->set(Identity::class, $identity);
        Assert::same($context->extension(Identity::class), $identity);
        Assert::same($context->extension(Identity::class)->name(), 'alice');
        $identity->state->value = 'changed';
        Assert::same($state->value, 'changed');
        Assert::same($context->extension(Identity::class), $identity); // @phpstan-ignore staticMethod.alreadyNarrowedType (Check identity again after mutation.)
        Assert::same($constructions, 1);
        $replacement = new User('bob');
        $context->set(Identity::class, $replacement);
        Assert::same($context->extension(Identity::class), $replacement);
        Assert::same($identity->name(), 'alice');
    }

    public function testExtensionErrorsUseOnErrorAndItsFailureFallsBackWithoutRecursion(): void
    {
        $handled = new Hono();
        $handled->get('/', static fn(Context $c): ResponseInterface => $c->text(
            $c->extension(Identity::class)->name(),
        ));
        $handled->onError(static function (Throwable $error, Context $c): ResponseInterface {
            Assert::instanceOf($error, LogicException::class);
            Assert::same($c->error, $error);
            return $c->text('Missing identity', 422);
        });
        Assert::same($handled->request('/')->getStatusCode(), 422);

        $calls = 0;
        $handled->onError(static function (Throwable $error, Context $c) use (&$calls): ResponseInterface {
            ++$calls;
            return $c->json($c->extension(stdClass::class));
        });
        $fallback = $handled->request('/');
        Assert::same($fallback->getStatusCode(), 500);
        Assert::same((string) $fallback->getBody(), 'Internal Server Error');
        Assert::same($calls, 1);
    }

    private function context(): Context
    {
        return new Context(new HonoRequest(new Psr17Factory()->createServerRequest('GET', 'http://localhost/')));
    }
}
