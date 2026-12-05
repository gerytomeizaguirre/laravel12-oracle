<?php

use App\Http\Middleware\AuditarDescargaPrivada;
use App\Http\Middleware\ExigirDosPasos;
use App\Http\Middleware\ProtegerPaginasDeCuenta;
use App\Http\Middleware\VerificarCuentaActiva;
use App\Support\Concurrencia\ErrorConcurrencia;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [AuditarDescargaPrivada::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('perfil.edit'));
        $middleware->alias([
            'cuenta.activa' => VerificarCuentaActiva::class,
            'dos.pasos' => ExigirDosPasos::class,
            'cuenta.privada' => ProtegerPaginasDeCuenta::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // E2.3B: 1213/1205 de MySQL agotados llegan como 503 controlado; el resto conserva el manejo habitual.
        $exceptions->report(fn (QueryException|DeadlockException $e) => ErrorConcurrencia::reportar($e));
        $exceptions->render(fn (QueryException|DeadlockException $e, Request $request) => ErrorConcurrencia::responder($e, $request));
    })->create();
