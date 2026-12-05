<?php

use App\Http\Controllers\Activos\DocumentoActivoController;
use App\Http\Controllers\Activos\InformeActivoController;
use Illuminate\Support\Facades\Route;

// Documentos e informe del activo. Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::middleware('can:viewAny,App\Models\Activo')->whereNumber(['activo', 'documento'])->group(function () {
    Route::post('/activos/{activo}/documentos', [DocumentoActivoController::class, 'store'])->name('activos.documentos.store');
    Route::post('/documentos-activo/{documento}/retirar', [DocumentoActivoController::class, 'retirar'])->name('activos.documentos.retirar');
    Route::get('/documentos-activo/{documento}', [DocumentoActivoController::class, 'descargar'])->name('activos.documentos.descargar');
    Route::get('/activos/{activo}/informe.pdf', InformeActivoController::class)->middleware('throttle:reportes')->name('activos.informe');
});
