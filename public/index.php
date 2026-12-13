<?php

declare(strict_types=1);

// Front controller (ADR-022 section 4). The only PHP file under public/.

use ChartaVacua\Http\Emitter;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;

// Never show errors to clients; they go to the error log.
ini_set('display_errors', '0');

$factory = require dirname(__DIR__) . '/bootstrap/application.php';
$application = $factory(dirname(__DIR__), array_map('strval', getenv()));

$psr17 = new Psr17Factory();
$emitter = new Emitter();
try {
    $request = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();
} catch (Throwable) {
    $emitter->emit(
        $psr17->createResponse(400)
            ->withHeader('Content-Type', 'application/problem+json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($psr17->createStream('{"status":400,"code":"http.bad_request"}')),
    );

    return;
}

$emitter->emit($application->handleHttp($request), $request->getMethod() !== 'HEAD');
