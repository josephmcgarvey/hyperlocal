<?php

use App\Http\Middleware\EnsureDeviceMatchesToken;
use App\Http\Middleware\IdempotentRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The exe.dev HTTPS proxy terminates TLS before forwarding to Laravel.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'device.token' => EnsureDeviceMatchesToken::class,
            'idempotent' => IdempotentRequest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The agent download is fetched by curl inside the installer, not by a
        // browser, so a failure there has to arrive as a message the script can
        // show rather than an HTML error page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('agent/download/*'),
        );
    })->create();
