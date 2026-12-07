<?php

use App\Http\Controllers\Proyectos\ProyectoInfraestructuraController;
use Illuminate\Support\Facades\Route;

// Versión reducida, etapa 7: proyectos de infraestructura. Incluido dentro del grupo autenticado de routes/web.php.
Route::controller(ProyectoInfraestructuraController::class)->prefix('proyectos-infraestructura')->name('proyectos-infraestructura.')
    ->whereNumber('proyecto')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{proyecto}', 'show')->name('show');
        Route::post('/{proyecto}/presupuesto', 'presupuesto')->name('presupuesto');
        Route::post('/{proyecto}/tareas', 'tarea')->name('tareas.store');
        Route::post('/{proyecto}/contratistas', 'contratista')->name('contratistas.store');
        Route::delete('/{proyecto}/contratistas/{proveedor}', 'quitarContratista')->whereNumber('proveedor')->name('contratistas.destroy');
        Route::patch('/{proyecto}/estado', 'estado')->name('estado');
    });
