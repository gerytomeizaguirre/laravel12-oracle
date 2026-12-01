<?php

use App\Http\Controllers\Activos\IndisponibilidadController;
use Illuminate\Support\Facades\Route;

Route::prefix('activos/{activo}/indisponibilidad')->name('activos.indisponibilidad.')
    ->whereNumber(['activo', 'periodo'])->controller(IndisponibilidadController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('/{periodo}/cerrar', 'cerrar')->name('cerrar');
        Route::patch('/{periodo}/corregir', 'corregir')->name('corregir');
    });
