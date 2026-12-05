<?php

/*
 * Fase 5 de SIGO 1.1: mejoras complementarias. Se incluye desde routes/web.php dentro del grupo autenticado
 * (auth, cuenta.activa, auth.session y cuenta.privada). Cada acción vuelve a autorizar con su Policy.
 */

use App\Http\Controllers\Dashboard\CentroMandoController;
use App\Http\Controllers\Inspecciones\InspeccionController;
use App\Http\Controllers\Inspecciones\PlantillaInspeccionController;
use App\Http\Controllers\Planificacion\GanttController;
use App\Http\Controllers\Qr\QrController;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Queries\Qr\ResolverCodigoQr;
use Illuminate\Support\Facades\Route;

// Mejora 1 (D-09, B-14): QR opaco autenticado. Resolver y la alternativa manual tienen límite de frecuencia; la ficha
// se abre con su Policy. Un identificador inexistente, invalidado o ajeno responde 404 indistinguible.
Route::controller(QrController::class)->name('qr.')->group(function () {
    Route::get('/q', 'manual')->name('manual');
    Route::post('/q', 'buscar')->middleware('throttle:30,1')->name('buscar');
    Route::get('/q/{token}', 'resolver')->where('token', ResolverCodigoQr::PATRON_TOKEN)->middleware('throttle:30,1')->name('resolver');
    Route::whereNumber(['activo', 'recurso'])->group(function () {
        Route::get('/activos/{activo}/qr', 'etiquetaActivo')->name('activo');
        Route::get('/activos/{activo}/qr/etiqueta.svg', 'svgActivo')->name('activo.svg');
        Route::post('/activos/{activo}/qr', 'generarActivo')->name('activo.generar');
        Route::patch('/activos/{activo}/qr/invalidar', 'invalidarActivo')->name('activo.invalidar');
        Route::get('/recursos/{recurso}/qr', 'etiquetaRecurso')->name('recurso');
        Route::get('/recursos/{recurso}/qr/etiqueta.svg', 'svgRecurso')->name('recurso.svg');
        Route::post('/recursos/{recurso}/qr', 'generarRecurso')->name('recurso.generar');
        Route::patch('/recursos/{recurso}/qr/invalidar', 'invalidarRecurso')->name('recurso.invalidar');
    });
});

// Mejora 2: inspecciones dinámicas. Plantillas versionadas (Administrador); registro y consulta con alcance por proceso.
Route::controller(PlantillaInspeccionController::class)->prefix('plantillas-inspeccion')->name('plantillas-inspeccion.')
    ->whereNumber('plantilla')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/nueva', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{plantilla}', 'show')->name('show');
        Route::get('/{plantilla}/nueva-version', 'edit')->name('edit');
        Route::put('/{plantilla}', 'update')->name('update');
        Route::patch('/{plantilla}/estado', 'estado')->name('estado');
        // Permiso de trabajo (D-36).
        Route::patch('/{plantilla}/permiso-trabajo', 'permisoTrabajo')->name('permiso-trabajo');
    });
Route::controller(InspeccionController::class)->prefix('inspecciones')->name('inspecciones.')
    ->whereNumber(['inspeccion', 'foto'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/registrar', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
        Route::get('/{inspeccion}', 'show')->name('show');
        Route::get('/{inspeccion}/fotos/{foto}', 'foto')->name('foto');
    });

// Mejora 3 (M11, D-11): centro de mando ejecutivo de solo lectura. Cada población aplica su scope visiblePara.
Route::get('/centro-mando', [CentroMandoController::class, 'index'])->name('centro-mando');

// Mejora 4: planificación visual Gantt (solo lectura) sobre las fechas existentes de M5 y M8.
Route::controller(GanttController::class)->group(function () {
    Route::get('/planificacion/gantt', 'cartera')->middleware('can:viewAny,'.Operacion::class)->name('gantt.cartera');
    Route::get('/operaciones/{operacion}/gantt', 'orden')->whereNumber('operacion')
        ->middleware('can:viewAny,'.Operacion::class)->name('gantt.orden');
    Route::get('/proyectos/{proyecto}/gantt', 'proyecto')->whereNumber('proyecto')
        ->middleware('can:viewAny,'.Proyecto::class)->name('gantt.proyecto');
});
