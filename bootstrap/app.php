<?php

use Illuminate\Database\QueryException;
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
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));
        // Lock wait timed out, or a deadlock survived the retries: ask the client to try again.
        $exceptions->render(fn (QueryException $e) => in_array($e->errorInfo[1] ?? null, [1205, 1213], true)
            ? response()->json(['error' => 'BUSY', 'message' => 'Very busy right now. Please try again.'], 503, ['Retry-After' => '1'])
            : null);
    })->create();
