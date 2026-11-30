<?php

use App\Http\Controllers\Proyectos\ObligacionContractualController;
use Illuminate\Support\Facades\Route;

// Se incluye dentro del grupo autenticado y con cuenta activa de web.php.
Route::prefix('contratos/{contrato}/obligaciones')->name('contratos.obligaciones.')
    ->whereNumber('contrato')->middleware('can:view,contrato')->controller(ObligacionContractualController::class)
    ->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
    });
