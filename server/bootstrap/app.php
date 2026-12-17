<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\AuthenticateUi;
use App\Http\Middleware\DecompressGzipRequest;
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
        // First, so every later middleware sees the inflated body
        $middleware->prepend(DecompressGzipRequest::class);
        $trusted = array_values(array_filter(array_map('trim', explode(',', (string) env('LANMON_TRUSTED_PROXIES', '127.0.0.1,::1')))));
        if ($trusted) {
            $middleware->trustProxies(at: in_array('*', $trusted, true) ? '*' : $trusted);
        }
        $middleware->alias([
            'agent' => AuthenticateAgent::class,
            'ui' => AuthenticateUi::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
