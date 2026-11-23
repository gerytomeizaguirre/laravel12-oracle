<?php

use App\Http\Middleware\ProtegerPaginasDeCuenta;
use App\Http\Middleware\VerificarCuentaActiva;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('perfil.edit'));
        $middleware->alias([
            'cuenta.activa' => VerificarCuentaActiva::class,
            'cuenta.privada' => ProtegerPaginasDeCuenta::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
