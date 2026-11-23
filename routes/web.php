<?php

use App\Http\Controllers\Acceso\ContrasenaController;
use App\Http\Controllers\Acceso\SesionController;
use App\Http\Controllers\Perfil\PerfilController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('perfil.edit');
});

Route::middleware('cuenta.privada')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/iniciar-sesion', [SesionController::class, 'create'])->name('login');
        Route::post('/iniciar-sesion', [SesionController::class, 'store'])->middleware('throttle:acceso')->name('login.store');
        Route::get('/recuperar-contrasena', [ContrasenaController::class, 'request'])->name('password.request');
        Route::post('/recuperar-contrasena', [ContrasenaController::class, 'email'])->middleware('throttle:recuperacion')->name('password.email');
        Route::get('/restablecer-contrasena/{token}', [ContrasenaController::class, 'reset'])->name('password.reset');
        Route::post('/restablecer-contrasena', [ContrasenaController::class, 'update'])->middleware('throttle:contrasenas')->name('password.update');
    });

    Route::post('/cerrar-sesion', [SesionController::class, 'destroy'])->middleware('auth')->name('logout');

    Route::middleware(['auth', 'cuenta.activa', 'auth.session'])->group(function () {
        Route::get('/mi-perfil', [PerfilController::class, 'edit'])->middleware('can:perfil.ver')->name('perfil.edit');
        Route::patch('/mi-perfil', [PerfilController::class, 'update'])->middleware(['can:perfil.actualizar', 'throttle:contrasenas'])->name('perfil.update');
        Route::put('/mi-perfil/contrasena', [PerfilController::class, 'password'])->middleware(['can:perfil.contrasena', 'throttle:contrasenas'])->name('perfil.password');
    });
});

Route::get('/verificacion-github', function () {
    return response(
        'Laravel 12 - GitHub + Dploy - Version 3 OK',
        200
    )->header('Content-Type', 'text/plain');
});
