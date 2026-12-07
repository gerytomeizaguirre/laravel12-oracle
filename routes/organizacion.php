<?php

use App\Http\Controllers\Organizacion\OrganizacionController;
use Illuminate\Support\Facades\Route;

/*
| Versión reducida, etapa 1b: organización por infraestructura (Supervisores de cada infraestructura e
| infraestructuras de cada operador). Hereda auth, cuenta activa y sesión del grupo;
| la autorización se comprueba en el controlador y en las acciones.
*/
Route::get('/organizacion', [OrganizacionController::class, 'index'])->name('organizacion.index');
Route::patch('/organizacion/infraestructuras/{infraestructura}/supervisores', [OrganizacionController::class, 'supervisores'])->name('organizacion.supervisores');
Route::patch('/organizacion/usuarios/{usuario}/infraestructuras', [OrganizacionController::class, 'infraestructurasOperador'])->name('organizacion.infraestructuras-operador');

