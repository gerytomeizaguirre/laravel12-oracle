<?php

use App\Http\Controllers\Acceso\ContrasenaController;
use App\Http\Controllers\Acceso\InvitacionController;
use App\Http\Controllers\Acceso\SesionController;
use App\Http\Controllers\Areas\AreaController;
use App\Http\Controllers\Operaciones\OperacionController;
use App\Http\Controllers\Perfil\PerfilController;
use App\Http\Controllers\Usuarios\UsuarioController;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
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
        Route::get('/activar-cuenta/{token}', [InvitacionController::class, 'show'])->name('invitacion.show');
        Route::post('/activar-cuenta', [InvitacionController::class, 'store'])->middleware('throttle:contrasenas')->name('invitacion.store');
    });

    Route::post('/cerrar-sesion', [SesionController::class, 'destroy'])->middleware('auth')->name('logout');

    Route::middleware(['auth', 'cuenta.activa', 'auth.session'])->group(function () {
        Route::get('/mi-perfil', [PerfilController::class, 'edit'])->middleware('can:perfil.ver')->name('perfil.edit');
        Route::patch('/mi-perfil', [PerfilController::class, 'update'])->middleware(['can:perfil.actualizar', 'throttle:contrasenas'])->name('perfil.update');
        Route::put('/mi-perfil/contrasena', [PerfilController::class, 'password'])->middleware(['can:perfil.contrasena', 'throttle:contrasenas'])->name('perfil.password');

        // Administración de usuarios: solo Administrador. Cada acción vuelve a autorizar con UserPolicy.
        Route::middleware('can:viewAny,'.User::class)->prefix('usuarios')->name('usuarios.')
            ->controller(UsuarioController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{usuario}', 'show')->whereNumber('usuario')->name('show');
                Route::get('/{usuario}/editar', 'edit')->whereNumber('usuario')->name('edit');
                Route::put('/{usuario}', 'update')->whereNumber('usuario')->name('update');
                Route::patch('/{usuario}/activar', 'activar')->whereNumber('usuario')->name('activar');
                Route::patch('/{usuario}/desactivar', 'desactivar')->whereNumber('usuario')->name('desactivar');
                Route::post('/{usuario}/enviar-acceso', 'enviarAcceso')->whereNumber('usuario')
                    ->middleware('throttle:contrasenas')->name('enviar-acceso');
            });

        // Áreas: los cuatro roles consultan según su alcance; solo Administrador administra.
        // AreaPolicy y Area::scopeVisiblePara aplican el alcance en cada acción y consulta.
        Route::middleware('can:viewAny,'.Area::class)->prefix('areas')->name('areas.')
            ->controller(AreaController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{area}', 'show')->whereNumber('area')->name('show');
                Route::get('/{area}/editar', 'edit')->whereNumber('area')->name('edit');
                Route::put('/{area}', 'update')->whereNumber('area')->name('update');
                Route::patch('/{area}/activar', 'activar')->whereNumber('area')->name('activar');
                Route::patch('/{area}/desactivar', 'desactivar')->whereNumber('area')->name('desactivar');
            });

        // Operaciones: los cuatro roles consultan según su alcance; Administrador y Supervisor gestionan.
        // OperacionPolicy y Operacion::scopeVisiblePara aplican el alcance en cada acción y consulta.
        Route::middleware('can:viewAny,'.Operacion::class)->prefix('operaciones')->name('operaciones.')
            ->controller(OperacionController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{operacion}', 'show')->whereNumber('operacion')->name('show');
                Route::get('/{operacion}/editar', 'edit')->whereNumber('operacion')->name('edit');
                Route::put('/{operacion}', 'update')->whereNumber('operacion')->name('update');
                Route::patch('/{operacion}/estado', 'cambiarEstado')->whereNumber('operacion')->name('estado');
            });
    });
});

Route::get('/verificacion-github', function () {
    return response(
        'Laravel 12 - GitHub + Dploy - Version 3 OK',
        200
    )->header('Content-Type', 'text/plain');
});
