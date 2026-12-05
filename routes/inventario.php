<?php

use App\Http\Controllers\Inventario\MaterialController;
use App\Http\Controllers\Inventario\MaterialUsadoController;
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
