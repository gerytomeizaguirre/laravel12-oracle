<?php

use App\Http\Controllers\Inventario\AlmacenController;
use App\Http\Controllers\Inventario\ConteoInventarioController;
use App\Http\Controllers\Inventario\DefectoMaterialController;
use App\Http\Controllers\Inventario\MaterialController;
use App\Http\Controllers\Inventario\MaterialUsadoController;
use App\Http\Controllers\Inventario\SolicitudMaterialController;
use App\Http\Controllers\Inventario\TrasladoMaterialController;
use Illuminate\Support\Facades\Route;

// Inventario de consumo (etapa 1). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::middleware('can:viewAny,App\Models\Material')->group(function () {
    Route::get('/materiales', [MaterialController::class, 'index'])->name('materiales.index');
    Route::get('/materiales/crear', [MaterialController::class, 'create'])->name('materiales.create');
    Route::post('/materiales', [MaterialController::class, 'store'])->name('materiales.store');
    Route::get('/materiales/{material}', [MaterialController::class, 'show'])->name('materiales.show');
    Route::get('/materiales/{material}/editar', [MaterialController::class, 'edit'])->name('materiales.edit');
    Route::put('/materiales/{material}', [MaterialController::class, 'update'])->name('materiales.update');
    Route::patch('/materiales/{material}/estado', [MaterialController::class, 'estado'])->name('materiales.estado');
    Route::post('/materiales/{material}/entradas', [MaterialController::class, 'entrada'])->name('materiales.entrada');
    Route::post('/materiales/{material}/ajustes', [MaterialController::class, 'ajuste'])->name('materiales.ajuste');
});

// Consumo y devolución desde el trabajo: los autoriza la política de la actividad o del mantenimiento.
Route::post('/actividades/{actividad}/materiales/{operacion}', [MaterialUsadoController::class, 'actividad'])
    ->whereIn('operacion', ['consumo', 'devolucion'])->whereNumber('actividad')->name('actividades.materiales');
Route::post('/mantenimientos/{mantenimiento}/materiales/{operacion}', [MaterialUsadoController::class, 'mantenimiento'])
    ->whereIn('operacion', ['consumo', 'devolucion'])->whereNumber('mantenimiento')->name('mantenimientos.materiales');

// Inventario, etapa 2: almacenes, traslados y conteos físicos.
Route::middleware('can:viewAny,App\Models\Material')->whereNumber(['almacen', 'traslado', 'conteo', 'material'])->group(function () {
    Route::get('/almacenes', [AlmacenController::class, 'index'])->name('almacenes.index');
    Route::get('/almacenes/crear', [AlmacenController::class, 'create'])->name('almacenes.create');
    Route::post('/almacenes', [AlmacenController::class, 'store'])->name('almacenes.store');
    Route::get('/almacenes/{almacen}/editar', [AlmacenController::class, 'edit'])->name('almacenes.edit');
    Route::put('/almacenes/{almacen}', [AlmacenController::class, 'update'])->name('almacenes.update');
    Route::patch('/almacenes/{almacen}/estado', [AlmacenController::class, 'estado'])->name('almacenes.estado');

    Route::get('/traslados-material', [TrasladoMaterialController::class, 'index'])->name('traslados-material.index');
    Route::post('/materiales/{material}/traslados', [TrasladoMaterialController::class, 'store'])->name('traslados-material.store');
    Route::get('/traslados-material/{traslado}', [TrasladoMaterialController::class, 'show'])->name('traslados-material.show');
    Route::post('/traslados-material/{traslado}/recibir', [TrasladoMaterialController::class, 'recibir'])->name('traslados-material.recibir');
    Route::post('/materiales/{material}/transferencias', [TrasladoMaterialController::class, 'solicitar'])->name('traslados-material.solicitar');
    Route::patch('/traslados-material/{traslado}/decidir', [TrasladoMaterialController::class, 'decidir'])->name('traslados-material.decidir');
    Route::post('/traslados-material/{traslado}/cancelar', [TrasladoMaterialController::class, 'cancelar'])->name('traslados-material.cancelar');

    Route::get('/conteos-inventario', [ConteoInventarioController::class, 'index'])->name('conteos-inventario.index');
    Route::get('/conteos-inventario/crear', [ConteoInventarioController::class, 'create'])->name('conteos-inventario.create');
    Route::post('/conteos-inventario', [ConteoInventarioController::class, 'store'])->name('conteos-inventario.store');
    Route::get('/conteos-inventario/{conteo}', [ConteoInventarioController::class, 'show'])->name('conteos-inventario.show');
    Route::put('/conteos-inventario/{conteo}', [ConteoInventarioController::class, 'update'])->name('conteos-inventario.update');
    Route::post('/conteos-inventario/{conteo}/aprobar', [ConteoInventarioController::class, 'aprobar'])->name('conteos-inventario.aprobar');
    Route::post('/conteos-inventario/{conteo}/{accion}', [ConteoInventarioController::class, 'cerrar'])->whereIn('accion', ['devolver', 'anular'])
        ->name('conteos-inventario.cerrar');
});

// Versión reducida: solicitudes de materiales desde la tarea.
Route::post('/tareas-trabajo/{tarea}/solicitudes-material', [SolicitudMaterialController::class, 'store'])->whereNumber('tarea')
    ->middleware('throttle:seguimiento')->name('solicitudes-material.store');
Route::controller(SolicitudMaterialController::class)->prefix('solicitudes-material')->name('solicitudes-material.')->whereNumber('solicitud')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{solicitud}', 'show')->name('show');
    Route::patch('/{solicitud}/decidir', 'decidir')->name('decidir');
    Route::post('/{solicitud}/entregar', 'entregar')->name('entregar');
    Route::post('/{solicitud}/uso', 'uso')->name('uso');
});

// Versión reducida: material defectuoso (bloqueo del lote y decisión del Supervisor).
Route::post('/tareas-trabajo/{tarea}/defectos-material', [DefectoMaterialController::class, 'store'])->whereNumber('tarea')
    ->middleware('throttle:seguimiento')->name('defectos-material.store');
Route::patch('/defectos-material/{reporte}', [DefectoMaterialController::class, 'decidir'])->whereNumber('reporte')->name('defectos-material.decidir');
Route::get('/defectos-material/{reporte}/evidencia', [DefectoMaterialController::class, 'evidencia'])->whereNumber('reporte')->name('defectos-material.evidencia');
