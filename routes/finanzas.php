<?php

use App\Http\Controllers\Finanzas\FinanzasController;
use Illuminate\Support\Facades\Route;

// Versión reducida, etapa 6: finanzas por infraestructura. Incluido dentro del grupo autenticado de routes/web.php.
Route::controller(FinanzasController::class)->prefix('finanzas')->name('finanzas.')->whereNumber(['presupuesto', 'reasignacion'])->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/{presupuesto}/distribucion', 'distribuir')->name('distribuir');
    Route::post('/{presupuesto}/reasignaciones', 'proponer')->name('proponer');
    Route::patch('/reasignaciones/{reasignacion}/decidir', 'decidir')->name('decidir');
    Route::post('/reasignaciones/{reasignacion}/ejecutar', 'ejecutar')->name('ejecutar');
    Route::post('/{presupuesto}/cierre', 'cierre')->name('cierre');
});
