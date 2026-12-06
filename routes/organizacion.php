<?php

use App\Http\Controllers\Organizacion\OrganizacionController;
use App\Http\Controllers\Organizacion\PrestamoOperadorController;
use Illuminate\Support\Facades\Route;

/*
| Versión reducida, etapa 1b: organización por infraestructura (responsable, base del operador, Supervisor
| financiero, sustituciones) y préstamos temporales de operadores. Hereda auth, cuenta activa y sesión del grupo;
| la autorización se comprueba en el controlador y en las acciones.
*/
Route::get('/organizacion', [OrganizacionController::class, 'index'])->name('organizacion.index');
Route::patch('/organizacion/infraestructuras/{infraestructura}/responsable', [OrganizacionController::class, 'responsable'])->name('organizacion.responsable');
Route::post('/organizacion/sustituciones', [OrganizacionController::class, 'sustituir'])->name('organizacion.sustituciones.store');
Route::patch('/organizacion/sustituciones/{sustitucion}/prorroga', [OrganizacionController::class, 'prorrogar'])->name('organizacion.sustituciones.prorroga');
Route::patch('/organizacion/sustituciones/{sustitucion}/terminar', [OrganizacionController::class, 'terminar'])->name('organizacion.sustituciones.terminar');
Route::patch('/organizacion/usuarios/{usuario}/base', [OrganizacionController::class, 'base'])->name('organizacion.base');
Route::patch('/organizacion/usuarios/{usuario}/financiero', [OrganizacionController::class, 'financiero'])->name('organizacion.financiero');

Route::get('/prestamos-operador', [PrestamoOperadorController::class, 'index'])->name('prestamos-operador.index');
Route::post('/prestamos-operador', [PrestamoOperadorController::class, 'store'])->name('prestamos-operador.store');
Route::patch('/prestamos-operador/{prestamo}/decision', [PrestamoOperadorController::class, 'decidir'])->name('prestamos-operador.decidir');
Route::patch('/prestamos-operador/{prestamo}/prorroga', [PrestamoOperadorController::class, 'prorroga'])->name('prestamos-operador.prorroga');
Route::patch('/prestamos-operador/{prestamo}/prorroga/decision', [PrestamoOperadorController::class, 'decidirProrroga'])->name('prestamos-operador.prorroga.decidir');
