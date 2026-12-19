<?php

declare(strict_types=1);

use JMac\Testing\Double;
use PhpHono\Adapter\SapiEmitter;
use PhpHono\Http\ResponseFactory;
use Psr\Http\Message\StreamInterface;

require dirname(__DIR__, levels: 3) . '/vendor/autoload.php';

$body = Double::for(StreamInterface::class);
$body->allows('eof')->returns(false);
$body->allows('isSeekable')->returns(false);
$body->expects('read')->with(8192)->times(1)->returns('');
$body->expects('close')->times(1);

$emitter = new SapiEmitter(static function (Throwable $error): void {
    echo $error::class, "\n", $error->getMessage(), "\n";
});
$emitter->emit(new ResponseFactory()->create($body));
Double::verify($body);
