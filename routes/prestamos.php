<?php

use App\Http\Controllers\Recursos\PrestamoRecursoController;
use Illuminate\Support\Facades\Route;

Route::get('/prestamos', [PrestamoRecursoController::class, 'index'])->name('prestamos.index');
Route::post('/prestamos', [PrestamoRecursoController::class, 'store'])->middleware('throttle:reservas')->name('prestamos.store');
