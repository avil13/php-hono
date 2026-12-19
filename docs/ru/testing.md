# Тестирование приложения

[English](../en/testing.md) | **Русский**

[Оглавление](overview.md) · Тесты приложений и реализованного API 1.0.

Format/lint, PHPStan и pre-commit входят в общий набор [проверок разработки](development.md). Hook проверяет staged PHP-код через Mago; полный набор тестов и проверку зависимостей по lockfile выполняет CI.

## Инструменты

Репозиторий использует [Testo](https://php-testo.github.io/) для проверок и наборов данных. Версия закреплена в `composer.lock`. В своём приложении [установите фреймворк](getting-started.md), затем добавьте Testo как dev-зависимость и запустите файл с тестами:

```sh
composer require --dev testo/testo
vendor/bin/testo --path=tests/AppTest.php
```

В этом репозитории `composer test` запускает весь набор тестов, а `composer check` добавляет Mago и PHPStan max.

## Проверка маршрута

Полный пример `tests/AppTest.php`:

```php
<?php

declare(strict_types=1);

use PhpHono\Context;
use PhpHono\Hono;
use Testo\Assert;
use Testo\Test;

#[Test]
final class AppTest
{
    public function testUserRouteReturnsJson(): void
    {
        $app = new Hono();
        $app->get('/users/:id', fn (Context $c) =>
            $c->json(['id' => $c->req->param('id')])
        );

        $response = $app->request('/users/42');

        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same(
            json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR),
            ['id' => '42'],
        );
    }

    public function testHeadUsesGetRouteWithoutResponseBody(): void
    {
        $app = new Hono();
        $app->get('/', fn (Context $c) =>
            $c->text('Hello', 200, ['X-Method' => $c->req->method()])
        );

        $response = $app->request('/', ['method' => 'HEAD']);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('X-Method'), 'HEAD');
        Assert::same((string) $response->getBody(), '');
    }

    public function testMalformedJsonReturnsBadRequest(): void
    {
        $app = new Hono();
        $app->post('/echo', fn (Context $c) => $c->json($c->req->json()));

        $response = $app->request('/echo', [
            'method' => 'POST',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{',
        ]);

        Assert::same($response->getStatusCode(), 400);
    }
}
```

JSON сравнивайте как структуру, когда тестируете данные API. Для text, binary body и форматирования HTML проверяйте bytes. Несколько Set-Cookie проверяйте через `getHeader('Set-Cookie')`, а не склеенную строку `getHeaderLine()`.

## Один набор данных — несколько сценариев

Отдельный пример класса `RouteTest`:

```php
<?php

declare(strict_types=1);

use PhpHono\Context;
use PhpHono\Hono;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
final class RouteTest
{
    public static function paths(): iterable
    {
        yield 'exact' => ['/users/42', 200];
        yield 'strict trailing slash' => ['/users/42/', 404];
        yield 'missing segment' => ['/users', 404];
    }

    #[DataProvider('paths')]
    public function testPath(string $path, int $expectedStatus): void
    {
        $app = new Hono();
        $app->get('/users/:id', fn (Context $c) => $c->text('Found'));

        Assert::same($app->request($path)->getStatusCode(), $expectedStatus);
    }
}
```

Регистрируйте все маршруты до первого `request()`. Добавление маршрутов между запросами одного экземпляра не поддерживается: таблица уже заморожена.

## Проверка состояния между запросами

Этот метод можно добавить в класс с атрибутом `#[Test]`. Он намеренно использует один экземпляр приложения:

```php
public function testContextDoesNotLeakBetweenRequests(): void
{
    $app = new \PhpHono\Hono();
    $app->get('/', function (\PhpHono\Context $c) {
        $wasPresent = $c->has('visited');
        $c->set('visited', true);

        return $c->json(['wasPresent' => $wasPresent]);
    });

    foreach ([1, 2] as $requestNumber) {
        $response = $app->request('/');
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        \Testo\Assert::false($data['wasPresent'], 'Request ' . $requestNumber);
    }
}
```

Так проверяется изоляция Context. Данные, которые приложение само сохранило в mutable closure, singleton или static property, автоматически не очищаются.

## Когда нужен реальный сервер

`request()` проверяет маршруты, middleware и HTTP messages, но не работу FPM или отправку bytes клиенту. Отдельно проверяйте SAPI uploads, ограничения размера на стороне PHP/web server, несколько Set-Cookie в HTTP-ответе и отсутствие body у HEAD. В репозитории есть реальные worker/streaming проверки: сброс состояния после ошибок, получение chunks до конца producer и отключение клиента.

Multipart-тест в памяти должен передавать подготовленный PSR request и признак успешного разбора; raw multipart body само по себе не разбирается. Детали приведены в [Request](request.md).

Сам фреймворк дополнительно проверяется эталонными сценариями зафиксированного Hono 4.13.16. Приложению этот JS harness не нужен. Совпадение нескольких ответов не означает поддержку всех Hono API — сверяйтесь с [матрицей совместимости](compatibility.md).
