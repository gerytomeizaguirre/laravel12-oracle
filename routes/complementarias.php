<?php

/*
 * Fase 5 de SIGO 1.1: mejoras complementarias. Se incluye desde routes/web.php dentro del grupo autenticado
 * (auth, cuenta.activa, auth.session y cuenta.privada). Cada acción vuelve a autorizar con su Policy.
 */

use App\Http\Controllers\Qr\QrController;
use App\Queries\Qr\ResolverCodigoQr;
use Illuminate\Support\Facades\Route;

// Mejora 1 (D-09, B-14): QR opaco autenticado. Resolver y la alternativa manual tienen límite de frecuencia; la ficha
// se abre con su Policy. Un identificador inexistente, invalidado o ajeno responde 404 indistinguible.
Route::controller(QrController::class)->name('qr.')->group(function () {
    Route::get('/q', 'manual')->name('manual');
    Route::post('/q', 'buscar')->middleware('throttle:30,1')->name('buscar');
    Route::get('/q/{token}', 'resolver')->where('token', ResolverCodigoQr::PATRON_TOKEN)->middleware('throttle:30,1')->name('resolver');
    Route::whereNumber('activo')->group(function () {
        Route::get('/activos/{activo}/qr', 'etiquetaActivo')->name('activo');
        Route::get('/activos/{activo}/qr/etiqueta.svg', 'svgActivo')->name('activo.svg');
        Route::post('/activos/{activo}/qr', 'generarActivo')->name('activo.generar');
        Route::patch('/activos/{activo}/qr/invalidar', 'invalidarActivo')->name('activo.invalidar');
    });
});
