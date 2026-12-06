<?php

use App\Http\Controllers\Adquisiciones\CotizacionCompraController;
use App\Http\Controllers\Adquisiciones\FacturaCompraController;
use App\Http\Controllers\Adquisiciones\OrdenCompraController;
use App\Http\Controllers\Adquisiciones\ReclamoProveedorController;
use App\Http\Controllers\Adquisiciones\SolicitudCompraController;
use Illuminate\Support\Facades\Route;

// Adquisiciones (etapa 1). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::middleware('can:viewAny,App\Models\SolicitudCompra')->whereNumber(['solicitud', 'orden', 'cotizacion', 'factura'])->group(function () {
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

    // Etapa 2: cotizaciones, facturas y pagos.
    Route::post('/solicitudes-compra/{solicitud}/cotizaciones', [CotizacionCompraController::class, 'store'])->name('cotizaciones-compra.store');
    Route::post('/cotizaciones-compra/{cotizacion}/descartar', [CotizacionCompraController::class, 'descartar'])->name('cotizaciones-compra.descartar');
    Route::get('/cotizaciones-compra/{cotizacion}/documento', [CotizacionCompraController::class, 'documento'])->name('cotizaciones-compra.documento');
    Route::post('/ordenes-compra/{orden}/facturas', [FacturaCompraController::class, 'store'])->name('facturas-compra.store');
    Route::post('/facturas-compra/{factura}/pagos', [FacturaCompraController::class, 'pagar'])->name('facturas-compra.pagar');
    Route::post('/facturas-compra/{factura}/anular', [FacturaCompraController::class, 'anular'])->name('facturas-compra.anular');
    Route::get('/facturas-compra/{factura}/documento', [FacturaCompraController::class, 'documento'])->name('facturas-compra.documento');
});

// Versión reducida: reclamos al proveedor por material defectuoso.
Route::controller(ReclamoProveedorController::class)->prefix('reclamos')->name('reclamos.')->whereNumber(['reclamo', 'reporte'])->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{reclamo}', 'show')->name('show');
    Route::post('/desde-defecto/{reporte}', 'desdeDefecto')->name('desde-defecto');
    Route::post('/{reclamo}/enviar', 'enviar')->name('enviar');
    Route::post('/{reclamo}/respuesta', 'responder')->name('responder');
    Route::post('/{reclamo}/confirmar-reembolso', 'confirmar')->name('confirmar');
    Route::post('/{reclamo}/cerrar', 'cerrar')->name('cerrar');
});
