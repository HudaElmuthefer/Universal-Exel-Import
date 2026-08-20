<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Bearer-token API auth only (no Sanctum SPA cookie/CSRF mode --
        // the React app sends Authorization: Bearer <token>, not cookies).

        // A column-split delimiter can legitimately BE a single space or
        // other whitespace character; the default TrimStrings middleware
        // would silently collapse it to an empty string before it ever
        // reaches the controller, breaking whitespace-delimited splits.
        $middleware->trimStrings(except: ['mapping.*.delimiter']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
