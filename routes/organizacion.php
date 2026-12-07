<?php

use App\Http\Controllers\Organizacion\OrganizacionController;
use Illuminate\Support\Facades\Route;

/*
| Versión reducida, etapa 1b: organización por infraestructura (responsable, infraestructuras de cada operador,
| Supervisor financiero y sustituciones). Hereda auth, cuenta activa y sesión del grupo;
| la autorización se comprueba en el controlador y en las acciones.
*/
Route::get('/organizacion', [OrganizacionController::class, 'index'])->name('organizacion.index');
Route::patch('/organizacion/infraestructuras/{infraestructura}/responsable', [OrganizacionController::class, 'responsable'])->name('organizacion.responsable');
Route::post('/organizacion/sustituciones', [OrganizacionController::class, 'sustituir'])->name('organizacion.sustituciones.store');
Route::patch('/organizacion/sustituciones/{sustitucion}/prorroga', [OrganizacionController::class, 'prorrogar'])->name('organizacion.sustituciones.prorroga');
Route::patch('/organizacion/sustituciones/{sustitucion}/terminar', [OrganizacionController::class, 'terminar'])->name('organizacion.sustituciones.terminar');
Route::patch('/organizacion/usuarios/{usuario}/infraestructuras', [OrganizacionController::class, 'infraestructurasOperador'])->name('organizacion.infraestructuras-operador');
Route::patch('/organizacion/usuarios/{usuario}/financiero', [OrganizacionController::class, 'financiero'])->name('organizacion.financiero');

