<?php

use App\Http\Controllers\Adquisiciones\OrdenCompraController;
use App\Http\Controllers\Adquisiciones\SolicitudCompraController;
use Illuminate\Support\Facades\Route;

// Adquisiciones (etapa 1). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::middleware('can:viewAny,App\Models\SolicitudCompra')->whereNumber(['solicitud', 'orden'])->group(function () {
    Route::get('/solicitudes-compra', [SolicitudCompraController::class, 'index'])->name('solicitudes-compra.index');
    Route::get('/solicitudes-compra/crear', [SolicitudCompraController::class, 'create'])->name('solicitudes-compra.create');
    Route::post('/solicitudes-compra', [SolicitudCompraController::class, 'store'])->name('solicitudes-compra.store');
    Route::get('/solicitudes-compra/{solicitud}', [SolicitudCompraController::class, 'show'])->name('solicitudes-compra.show');
    Route::get('/solicitudes-compra/{solicitud}/editar', [SolicitudCompraController::class, 'edit'])->name('solicitudes-compra.edit');
    Route::put('/solicitudes-compra/{solicitud}', [SolicitudCompraController::class, 'update'])->name('solicitudes-compra.update');
    Route::post('/solicitudes-compra/{solicitud}/decision', [SolicitudCompraController::class, 'decidir'])->name('solicitudes-compra.decidir');
    Route::post('/solicitudes-compra/{solicitud}/cancelar', [SolicitudCompraController::class, 'cancelar'])->name('solicitudes-compra.cancelar');
    Route::get('/solicitudes-compra/{solicitud}/orden-compra', [OrdenCompraController::class, 'create'])->name('ordenes-compra.create');
    Route::post('/solicitudes-compra/{solicitud}/orden-compra', [OrdenCompraController::class, 'store'])->name('ordenes-compra.store');

    Route::get('/ordenes-compra', [OrdenCompraController::class, 'index'])->name('ordenes-compra.index');
    Route::get('/ordenes-compra/{orden}', [OrdenCompraController::class, 'show'])->name('ordenes-compra.show');
    Route::post('/ordenes-compra/{orden}/recepciones', [OrdenCompraController::class, 'recibir'])->name('ordenes-compra.recibir');
    Route::post('/ordenes-compra/{orden}/{accion}', [OrdenCompraController::class, 'finalizar'])->whereIn('accion', ['cerrar', 'anular'])
        ->name('ordenes-compra.finalizar');
});
