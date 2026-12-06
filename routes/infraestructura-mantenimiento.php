<?php

use App\Http\Controllers\Activos\FallaInfraestructuraController;
use App\Http\Controllers\Activos\InfraestructuraController;
use App\Http\Controllers\Mantenimientos\AvisoRiesgoController;
use App\Http\Controllers\Mantenimientos\MantenimientoController;
use App\Http\Controllers\Mantenimientos\MatrizMantenimientoController;
use App\Http\Controllers\Mantenimientos\PrediccionController;
use App\Http\Controllers\Mantenimientos\RevisionReportePublicoController;
use App\Http\Controllers\Mantenimientos\TareaTrabajoController;
use App\Http\Controllers\Mantenimientos\TrabajoHoyController;
use App\Http\Controllers\Presupuestos\PresupuestoAnualController;
use App\Http\Controllers\Proyectos\ObraProyectoController;
use Illuminate\Support\Facades\Route;

// Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.

Route::get('/trabajo-hoy', TrabajoHoyController::class)->name('trabajo-hoy');

// Infraestructura crítica (dentro de «Activos»).
Route::get('/infraestructuras', [InfraestructuraController::class, 'index'])->name('infraestructuras.index');
Route::get('/infraestructuras/crear', [InfraestructuraController::class, 'create'])->name('infraestructuras.create');
Route::post('/infraestructuras', [InfraestructuraController::class, 'store'])->name('infraestructuras.store');
Route::get('/infraestructuras/{infraestructura}', [InfraestructuraController::class, 'show'])->name('infraestructuras.show');
Route::get('/infraestructuras/{infraestructura}/editar', [InfraestructuraController::class, 'edit'])->name('infraestructuras.edit');
Route::put('/infraestructuras/{infraestructura}', [InfraestructuraController::class, 'update'])->name('infraestructuras.update');
Route::patch('/infraestructuras/{infraestructura}/baja', [InfraestructuraController::class, 'darDeBaja'])->name('infraestructuras.baja');
Route::patch('/infraestructuras/{infraestructura}/reactivar', [InfraestructuraController::class, 'reactivar'])->name('infraestructuras.reactivar');
Route::get('/infraestructuras/{infraestructura}/reportar-falla', [FallaInfraestructuraController::class, 'create'])->name('infraestructuras.falla.create');
Route::post('/infraestructuras/{infraestructura}/reportar-falla', [FallaInfraestructuraController::class, 'store'])->middleware('throttle:seguimiento')->name('infraestructuras.falla.store');
Route::post('/activos/{activo}/qr-publico', [RevisionReportePublicoController::class, 'generarToken'])->name('activos.qr-publico.generar');
Route::delete('/activos/{activo}/qr-publico', [RevisionReportePublicoController::class, 'revocarToken'])->name('activos.qr-publico.revocar');

// Mantenimientos y su plan de ejecución.
Route::get('/mantenimientos', [MantenimientoController::class, 'index'])->name('mantenimientos.index');
Route::get('/mantenimientos/crear', [MantenimientoController::class, 'create'])->name('mantenimientos.create');
Route::post('/mantenimientos', [MantenimientoController::class, 'store'])->name('mantenimientos.store');
Route::get('/mantenimientos/{mantenimiento}', [MantenimientoController::class, 'show'])->withTrashed()->name('mantenimientos.show');
Route::get('/mantenimientos/{mantenimiento}/editar', [MantenimientoController::class, 'edit'])->name('mantenimientos.edit');
Route::put('/mantenimientos/{mantenimiento}', [MantenimientoController::class, 'update'])->name('mantenimientos.update');
Route::patch('/mantenimientos/{mantenimiento}/responsable', [MantenimientoController::class, 'asignar'])->name('mantenimientos.responsable');
Route::patch('/mantenimientos/{mantenimiento}/estado', [MantenimientoController::class, 'estado'])->name('mantenimientos.estado');
Route::post('/mantenimientos/{mantenimiento}/revision', [MantenimientoController::class, 'revisar'])->name('mantenimientos.revision');
Route::delete('/mantenimientos/{mantenimiento}', [MantenimientoController::class, 'destroy'])->name('mantenimientos.destroy');
Route::patch('/mantenimientos/{mantenimiento}/restaurar', [MantenimientoController::class, 'restore'])->withTrashed()->name('mantenimientos.restore');
Route::post('/mantenimientos/{mantenimiento}/tareas', [MantenimientoController::class, 'tarea'])->name('mantenimientos.tareas.store');
Route::post('/mantenimientos/{mantenimiento}/movimientos', [MantenimientoController::class, 'movimiento'])->name('mantenimientos.movimientos.store');
Route::get('/activos/{activo}/prediccion', PrediccionController::class)->name('prediccion.activo');

// Tareas de mantenimientos y proyectos.
Route::get('/tareas-trabajo', [TareaTrabajoController::class, 'index'])->name('tareas-trabajo.index');
Route::get('/tareas-trabajo/crear', [TareaTrabajoController::class, 'create'])->name('tareas-trabajo.create');
Route::post('/tareas-trabajo', [TareaTrabajoController::class, 'store'])->middleware('throttle:seguimiento')->name('tareas-trabajo.store');
Route::get('/tareas-trabajo/{tarea}', [TareaTrabajoController::class, 'show'])->whereNumber('tarea')->withTrashed()->name('tareas-trabajo.show');
Route::get('/tareas-trabajo/{tarea}/editar', [TareaTrabajoController::class, 'edit'])->whereNumber('tarea')->name('tareas-trabajo.edit');
Route::put('/tareas-trabajo/{tarea}', [TareaTrabajoController::class, 'update'])->whereNumber('tarea')->name('tareas-trabajo.update');
Route::patch('/tareas-trabajo/{tarea}/avance', [TareaTrabajoController::class, 'avanzar'])->name('tareas-trabajo.avance');
Route::patch('/tareas-trabajo/{tarea}/responsable', [TareaTrabajoController::class, 'reasignar'])->name('tareas-trabajo.responsable');
Route::put('/tareas-trabajo/{tarea}/operadores', [TareaTrabajoController::class, 'operadores'])->name('tareas-trabajo.operadores');
Route::delete('/tareas-trabajo/{tarea}', [TareaTrabajoController::class, 'destroy'])->name('tareas-trabajo.destroy');
Route::patch('/tareas-trabajo/{tarea}/restaurar', [TareaTrabajoController::class, 'restore'])->withTrashed()->name('tareas-trabajo.restore');
Route::get('/tareas-trabajo/{tarea}/evidencia', [TareaTrabajoController::class, 'evidencia'])->withTrashed()->name('tareas-trabajo.evidencia');

// Matriz anual de mantenimiento en Excel (.xlsx real).
Route::get('/reportes/matriz-mantenimiento', [MatrizMantenimientoController::class, 'index'])->name('matriz-mantenimiento.index');
Route::get('/reportes/matriz-mantenimiento/xlsx', [MatrizMantenimientoController::class, 'descargar'])->name('matriz-mantenimiento.descargar');

// Presupuesto anual por áreas.
Route::get('/presupuestos-anuales', [PresupuestoAnualController::class, 'index'])->name('presupuestos-anuales.index');
Route::get('/presupuestos-anuales/crear', [PresupuestoAnualController::class, 'create'])->name('presupuestos-anuales.create');
Route::post('/presupuestos-anuales', [PresupuestoAnualController::class, 'store'])->name('presupuestos-anuales.store');
Route::get('/presupuestos-anuales/{presupuesto}', [PresupuestoAnualController::class, 'show'])->name('presupuestos-anuales.show');
Route::put('/presupuestos-anuales/{presupuesto}/distribucion', [PresupuestoAnualController::class, 'distribuir'])->name('presupuestos-anuales.distribuir');
Route::post('/presupuestos-anuales/{presupuesto}/reasignaciones', [PresupuestoAnualController::class, 'reasignar'])->name('presupuestos-anuales.reasignar');
Route::post('/presupuestos-anuales/{presupuesto}/retiros', [PresupuestoAnualController::class, 'retirar'])->name('presupuestos-anuales.retirar');

// Proyectos de construcción: obra, tareas, presupuesto e infraestructura resultante.
Route::get('/proyectos/{proyecto}/obra', [ObraProyectoController::class, 'show'])->name('obra-proyecto.show');
Route::patch('/proyectos/{proyecto}/obra/ubicacion', [ObraProyectoController::class, 'ubicacion'])->name('obra-proyecto.ubicacion');
Route::post('/proyectos/{proyecto}/obra/tareas', [ObraProyectoController::class, 'tarea'])->name('obra-proyecto.tareas.store');
Route::post('/proyectos/{proyecto}/obra/movimientos', [ObraProyectoController::class, 'movimiento'])->name('obra-proyecto.movimientos.store');
Route::post('/proyectos/{proyecto}/obra/infraestructura', [ObraProyectoController::class, 'infraestructura'])->name('obra-proyecto.infraestructura');

// Reportes públicos recibidos por QR (sección de «Tickets»).
Route::get('/reportes-qr', [RevisionReportePublicoController::class, 'index'])->name('reportes-qr.index');
Route::get('/reportes-qr/{reporte}', [RevisionReportePublicoController::class, 'show'])->name('reportes-qr.show');
Route::get('/reportes-qr/{reporte}/foto', [RevisionReportePublicoController::class, 'foto'])->name('reportes-qr.foto');
Route::patch('/reportes-qr/{reporte}/decision', [RevisionReportePublicoController::class, 'decidir'])->name('reportes-qr.decidir');
Route::post('/reportes-qr/{reporte}/correctivo', [RevisionReportePublicoController::class, 'correctivo'])->name('reportes-qr.correctivo');
Route::patch('/reportes-qr/{reporte}/verificacion', [RevisionReportePublicoController::class, 'verificar'])->name('reportes-qr.verificar');

// Versión reducida, etapa 8: avisos de riesgo predictivo.
Route::get('/avisos-riesgo', [AvisoRiesgoController::class, 'index'])->name('avisos-riesgo.index');
Route::post('/avisos-riesgo/{aviso}/programar', [AvisoRiesgoController::class, 'programar'])->whereNumber('aviso')->name('avisos-riesgo.programar');
Route::post('/avisos-riesgo/{aviso}/descartar', [AvisoRiesgoController::class, 'descartar'])->whereNumber('aviso')->name('avisos-riesgo.descartar');
