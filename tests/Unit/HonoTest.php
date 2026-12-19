<?php

declare(strict_types=1);

namespace PhpHono\Tests\Unit;

use LogicException;
use PhpHono\Context;
use PhpHono\Hono;
use PhpHono\HttpException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Throwable;

#[Test]
final class HonoTest
{
    public function testOverlappingRoutesAndOnionOrder(): void
    {
        $trace = [];
        $app = new Hono();
        $app->use('/users/*', static function (Context $c, callable $next) use (&$trace): void {
            $trace[] = 'before';
            $next();
            $trace[] = 'after';
            $c->header('X-Middleware', 'yes');
        });
        $app->get('/users/:id', static function (Context $c, callable $next) use (&$trace): void {
            $trace[] = $c->req->param('id');
            $next();
        });
        $app->get('/users/me', static fn(Context $c): ResponseInterface => $c->text('profile'));
        $response = $app->request('/users/me');
        Assert::same($trace, ['before', 'me', 'after']);
        Assert::same((string) $response->getBody(), 'profile');
        Assert::same($response->getHeaderLine('X-Middleware'), 'yes');
    }

    public function testExplicitReplacementAndIgnoredReturnAfterNext(): void
    {
        $app = new Hono();
        $app->use('*', static function (Context $c, callable $next): ResponseInterface {
            $next();
            return $c->text('ignored');
        });
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text('original'));
        Assert::same((string) $app->request('/')->getBody(), 'original');

        $other = new Hono();
        $other->use('*', static function (Context $c, callable $next): void {
            $next();
            $c->setResponse($c->text('replacement', 202));
        });
        $other->get('/', static fn(Context $c): ResponseInterface => $c->json(['old' => true], 200, [
            'ETag' => 'old',
            'X-Keep' => 'yes',
        ]));
        $response = $other->request('/');
        Assert::same($response->getStatusCode(), 202);
        Assert::same((string) $response->getBody(), 'replacement');
        Assert::false($response->hasHeader('ETag'));
        Assert::same($response->getHeaderLine('X-Keep'), 'yes');
    }

    public function testDownstreamErrorsAreResponsesAndFailingErrorHandlerFallsBack(): void
    {
        $app = new Hono();
        $app->use('*', static function (Context $c, callable $next): void {
            $next();
            $c->header('X-After', 'yes');
        });
        $app->get('/', static function (): never {
            throw new RuntimeException('private detail');
        });
        $response = $app->request('/');
        Assert::same($response->getStatusCode(), 500);
        Assert::same((string) $response->getBody(), 'Internal Server Error');
        Assert::same($response->getHeaderLine('X-After'), 'yes');
        $app->onError(static function (): never {
            throw new RuntimeException('another private detail');
        });
        Assert::same((string) $app->request('/')->getBody(), 'Internal Server Error');
    }

    public function testMissingResponseAndDoubleNextAreErrors(): void
    {
        foreach ([false, true] as $twice) {
            $app = new Hono();
            $app->use('*', static function (Context $c, callable $next) use ($twice): void {
                if ($twice) {
                    $next();
                    $next();
                }
            });
            $app->get('/', static fn(Context $c): ResponseInterface => $c->text('ok'));
            Assert::same($app->request('/')->getStatusCode(), 500);
        }
    }

    public function testHeadBodylessStatusesAndDefaultMethodMiss(): void
    {
        $app = new Hono();
        $app->get('/', static fn(Context $c): ResponseInterface => $c->text($c->req->method(), 200, [
            'Content-Length' => '4',
        ]));
        $app->get('/empty', static fn(Context $c): ResponseInterface => $c->text('discard', 204));
        $head = $app->request('/', ['method' => 'HEAD']);
        Assert::same((string) $head->getBody(), '');
        Assert::same($head->getHeaderLine('Content-Length'), '4');
        $lowercaseHead = $app->request('/', ['method' => 'head']);
        Assert::same($lowercaseHead->getStatusCode(), 200);
        Assert::same((string) $lowercaseHead->getBody(), '');
        Assert::same((string) $app->request('/empty')->getBody(), '');
        Assert::same($app->request('/', ['method' => 'POST'])->getStatusCode(), 404);
    }

    public function testMountedErrorHandlerSnapshotAndBasePathFreeze(): void
    {
        $child = new Hono();
        $child->onError(static fn(Throwable $e, Context $c): ResponseInterface => $c->text('child', 422));
        $child->get('/x', static function (): never {
            throw new RuntimeException();
        });
        $app = new Hono();
        $app->route('/v1', $child);
        $child->get('/later', static fn(Context $c): ResponseInterface => $c->text('later'));
        $view = $app->basePath('/v2');
        $view->get('/x', static fn(Context $c): ResponseInterface => $c->text('view'));
        Assert::same((string) $app->request('/v1/x')->getBody(), 'child');
        Assert::same($app->request('/v1/later')->getStatusCode(), 404);
        Assert::same((string) $app->request('/v2/x')->getBody(), 'view');
        Expect::exception(LogicException::class);
        $view->get('/late', static fn(Context $c): ResponseInterface => $c->text('late'));
    }

    public function testContextStateIsolatedAcrossRequests(): void
    {
        $app = new Hono(env: ['mode' => 'configured']);
        $app->get('/', static function (Context $c): ResponseInterface {
            $old = $c->get('old');
            $c->set('old', true);
            return $c->json(['old' => $old, 'env' => $c->env]);
        });
        Assert::same(
            (string) $app->request('/', [], ['mode' => 'one'])->getBody(),
            '{"old":null,"env":{"mode":"one"}}',
        );
        Assert::same((string) $app->request('/')->getBody(), '{"old":null,"env":[]}');
    }

    public function testHttpExceptionAndMalformedRequest(): void
    {
        $app = new Hono();
        $app->get('/error', static function (Context $c): never {
            throw new HttpException(409, 'Conflict', $c->text('custom', 400));
        });
        Assert::same($app->request('/error')->getStatusCode(), 409);
        Assert::same((string) $app->request('/error')->getBody(), 'custom');
        Assert::same($app->request('/bad%GG')->getStatusCode(), 400);
    }
}
