<?php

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
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(
            static fn (Request $request): ?string => $request->is('api/*') ? null : route('login')
        );
        $middleware->alias([
            'role' => App\Http\Middleware\EnsureRole::class,
            'account.active' => App\Http\Middleware\EnsureAccountActive::class,
            'permission' => App\Http\Middleware\EnsurePermission::class,
            'password.change.required' => App\Http\Middleware\EnsurePasswordChangeComplete::class,
            'landlord.activity' => App\Http\Middleware\RecordLandlordActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, \Throwable $exception): bool => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
