<?php

use App\Http\Controllers\Acceso\ContrasenaController;
use App\Http\Controllers\Acceso\DesafioDosPasosController;
use App\Http\Controllers\Acceso\InvitacionController;
use App\Http\Controllers\Acceso\SesionController;
use App\Http\Controllers\Activos\ActivoController;
use App\Http\Controllers\Activos\TipoActivoController;
use App\Http\Controllers\Areas\AprobadorAreaController;
use App\Http\Controllers\Areas\AreaController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Mantenimientos\ReportePublicoController;
use App\Http\Controllers\Medicion\AlertaCondicionController;
use App\Http\Controllers\Medicion\LecturaController;
use App\Http\Controllers\Medicion\MedicionController;
use App\Http\Controllers\Medicion\VariableMedicionController;
use App\Http\Controllers\Notificaciones\NotificacionController;
use App\Http\Controllers\Perfil\DosPasosController;
use App\Http\Controllers\Perfil\PerfilController;
use App\Http\Controllers\PlanEjecucionController;
use App\Http\Controllers\Presupuestos\CatalogoPresupuestarioController;
use App\Http\Controllers\Procesos\AccesoProcesoController;
use App\Http\Controllers\Procesos\ProcesoController;
use App\Http\Controllers\Procesos\SubareaController;
use App\Http\Controllers\Proyectos\HomologacionController;
use App\Http\Controllers\Proyectos\ProveedorController;
use App\Http\Controllers\Proyectos\RegularizacionAlcanceProveedorController;
use App\Http\Controllers\Reportes\ReporteController;
use App\Http\Controllers\Tickets\TicketController;
use App\Http\Controllers\Usuarios\UsuarioController;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\User;
use App\Models\VariableMedicion;
use Illuminate\Support\Facades\Route;

// Fase 1: la página inicial es el Panel de control; el despacho F1.4 conserva su ruta.
Route::get('/', function () {
    return redirect()->route('dashboard');
});

Route::middleware('cuenta.privada')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/iniciar-sesion', [SesionController::class, 'create'])->name('login');
        Route::post('/iniciar-sesion', [SesionController::class, 'store'])->middleware('throttle:acceso')->name('login.store');
        // Verificación en 2 pasos (D-35): segundo paso del acceso, tras validar la contraseña.
        Route::get('/iniciar-sesion/verificacion', [DesafioDosPasosController::class, 'create'])->name('login.dos-pasos');
        Route::post('/iniciar-sesion/verificacion', [DesafioDosPasosController::class, 'store'])->middleware('throttle:acceso')->name('login.dos-pasos.store');
        Route::post('/iniciar-sesion/verificacion/cancelar', [DesafioDosPasosController::class, 'cancelar'])->name('login.dos-pasos.cancelar');
        Route::get('/recuperar-contrasena', [ContrasenaController::class, 'request'])->name('password.request');
        Route::post('/recuperar-contrasena', [ContrasenaController::class, 'email'])->middleware('throttle:recuperacion')->name('password.email');
        Route::get('/restablecer-contrasena/{token}', [ContrasenaController::class, 'reset'])->name('password.reset');
        Route::post('/restablecer-contrasena', [ContrasenaController::class, 'update'])->middleware('throttle:contrasenas')->name('password.update');
        Route::get('/activar-cuenta/{token}', [InvitacionController::class, 'show'])->name('invitacion.show');
        Route::post('/activar-cuenta', [InvitacionController::class, 'store'])->middleware('throttle:contrasenas')->name('invitacion.store');
    });

    Route::post('/cerrar-sesion', [SesionController::class, 'destroy'])->middleware('auth')->name('logout');

    Route::middleware(['auth', 'cuenta.activa', 'auth.session', 'dos.pasos'])->group(function () {
        Route::get('/panel', [DashboardController::class, 'index'])->name('dashboard');
        // Notificaciones internas propias.
        // Versión reducida, etapa 9: plan de ejecución y guía de uso.
        Route::get('/plan-ejecucion', PlanEjecucionController::class)->name('plan-ejecucion');
        Route::view('/guia', 'guia.index')->name('guia');
        Route::prefix('notificaciones')->name('notificaciones.')->controller(NotificacionController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::patch('/leidas', 'leerSeleccionadas')->name('leer-seleccionadas');
            Route::patch('/{notificacion}/leida', 'leer')->whereUuid('notificacion')->name('leer');
            Route::post('/{notificacion}/abrir', 'abrir')->whereUuid('notificacion')->name('abrir');
        });
        // M11.3: reportes institucionales. Cada reporte se autoriza en el controlador en cada solicitud (vista previa y descarga).
        Route::prefix('reportes')->name('reportes.')->controller(ReporteController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{reporte}/exportar/{formato}', 'exportar')->where('reporte', '[a-z]{1,40}')
                ->whereIn('formato', ['pdf', 'xlsx'])->middleware('throttle:reportes')->name('exportar');
        });
        // Tickets (versión reducida): registro sobre un activo y decisión del Supervisor (correctivo o descarte).
        Route::middleware('can:viewAny,'.Ticket::class)->prefix('tickets')->name('tickets.')
            ->controller(TicketController::class)->whereNumber('ticket')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{ticket}', 'show')->name('show');
                Route::patch('/{ticket}/evaluar', 'evaluar')->name('evaluar');
                Route::post('/{ticket}/correctivo', 'correctivo')->middleware('throttle:seguimiento')->name('correctivo');
                Route::patch('/{ticket}/descartar', 'descartar')->name('descartar');
            });
        Route::get('/mi-perfil', [PerfilController::class, 'edit'])->middleware('can:perfil.ver')->name('perfil.edit');
        Route::patch('/mi-perfil', [PerfilController::class, 'update'])->middleware(['can:perfil.actualizar', 'throttle:contrasenas'])->name('perfil.update');
        Route::put('/mi-perfil/contrasena', [PerfilController::class, 'password'])->middleware(['can:perfil.contrasena', 'throttle:contrasenas'])->name('perfil.password');
        // Verificación en 2 pasos de la propia cuenta (D-35).
        Route::middleware('can:perfil.ver')->controller(DosPasosController::class)->prefix('mi-perfil/verificacion-dos-pasos')->group(function () {
            Route::get('/', 'show')->name('perfil.dos-pasos');
            Route::post('/iniciar', 'iniciar')->name('perfil.dos-pasos.iniciar');
            Route::post('/confirmar', 'confirmar')->middleware('throttle:contrasenas')->name('perfil.dos-pasos.confirmar');
            Route::post('/codigos', 'regenerar')->middleware('throttle:contrasenas')->name('perfil.dos-pasos.regenerar');
            Route::post('/desactivar', 'desactivar')->middleware('throttle:contrasenas')->name('perfil.dos-pasos.desactivar');
        });

        // F1.4: navegación «¿Qué va a trabajar hoy?». Solo consulta; el alcance lo da proceso_usuario.

        // Administración de usuarios: solo Administrador. Cada acción vuelve a autorizar con UserPolicy.
        Route::middleware('can:viewAny,'.User::class)->prefix('usuarios')->name('usuarios.')
            ->controller(UsuarioController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{usuario}', 'show')->whereNumber('usuario')->name('show');
                Route::get('/{usuario}/editar', 'edit')->whereNumber('usuario')->name('edit');
                Route::put('/{usuario}', 'update')->whereNumber('usuario')->name('update');
                Route::patch('/{usuario}/activar', 'activar')->whereNumber('usuario')->name('activar');
                Route::patch('/{usuario}/desactivar', 'desactivar')->whereNumber('usuario')->name('desactivar');
                Route::post('/{usuario}/enviar-acceso', 'enviarAcceso')->whereNumber('usuario')
                    ->middleware('throttle:contrasenas')->name('enviar-acceso');
                Route::post('/{usuario}/dos-pasos/restablecer', 'restablecerDosPasos')->whereNumber('usuario')->name('dos-pasos.restablecer');
            });

        // Áreas: los cuatro roles consultan según su alcance; solo Administrador administra.
        // AreaPolicy y Area::scopeVisiblePara aplican el alcance en cada acción y consulta.
        Route::middleware('can:viewAny,'.Area::class)->prefix('areas')->name('areas.')
            ->controller(AreaController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{area}', 'show')->whereNumber('area')->name('show');
                Route::get('/{area}/editar', 'edit')->whereNumber('area')->name('edit');
                Route::put('/{area}', 'update')->whereNumber('area')->name('update');
                Route::patch('/{area}/activar', 'activar')->whereNumber('area')->name('activar');
                Route::patch('/{area}/desactivar', 'desactivar')->whereNumber('area')->name('desactivar');
            });
        // M5.3: aprobadores técnicos de órdenes del área (capacidad designada por el Administrador).
        Route::middleware('can:viewAny,'.Area::class)->prefix('areas')->name('areas.aprobadores.')
            ->whereNumber(['area', 'usuario'])->controller(AprobadorAreaController::class)->group(function () {
                Route::post('/{area}/aprobadores', 'store')->name('store');
                Route::patch('/{area}/aprobadores/{usuario}/revocar', 'revocar')->name('revocar');
            });

        // F1.1: alcance explícito por proceso, independiente de áreas y de los módulos anteriores.
        Route::middleware('can:viewAny,'.Proceso::class)->prefix('procesos')->name('procesos.')
            ->whereNumber(['proceso', 'subarea', 'usuario'])->group(function () {
                Route::controller(ProcesoController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/crear', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{proceso}', 'show')->name('show');
                    Route::get('/{proceso}/editar', 'edit')->name('edit');
                    Route::put('/{proceso}', 'update')->name('update');
                    Route::patch('/{proceso}/activar', 'activar')->name('activar');
                    Route::patch('/{proceso}/desactivar', 'desactivar')->name('desactivar');
                });
                Route::controller(SubareaController::class)->scopeBindings()->group(function () {
                    Route::get('/{proceso}/subareas/crear', 'create')->name('subareas.create');
                    Route::post('/{proceso}/subareas', 'store')->name('subareas.store');
                    Route::get('/{proceso}/subareas/{subarea}', 'show')->name('subareas.show');
                    Route::get('/{proceso}/subareas/{subarea}/editar', 'edit')->name('subareas.edit');
                    Route::put('/{proceso}/subareas/{subarea}', 'update')->name('subareas.update');
                    Route::patch('/{proceso}/subareas/{subarea}/activar', 'activar')->name('subareas.activar');
                    Route::patch('/{proceso}/subareas/{subarea}/desactivar', 'desactivar')->name('subareas.desactivar');
                });
                Route::controller(AccesoProcesoController::class)->group(function () {
                    Route::get('/{proceso}/accesos', 'index')->name('accesos.index');
                    Route::post('/{proceso}/accesos', 'store')->name('accesos.store');
                    Route::patch('/{proceso}/accesos/{usuario}/revocar', 'revocar')->name('accesos.revocar');
                });
            });

        // F1.2 (nuevo M3): tipos de activo (solo Administrador) y activos individuales con alcance por proceso.
        Route::middleware('can:viewAny,'.TipoActivo::class)->prefix('tipos-activo')->name('tipos-activo.')
            ->whereNumber(['tipo', 'proceso'])->controller(TipoActivoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{tipo}', 'show')->name('show');
                Route::get('/{tipo}/editar', 'edit')->name('edit');
                Route::put('/{tipo}', 'update')->name('update');
                Route::patch('/{tipo}/activar', 'activar')->name('activar');
                Route::patch('/{tipo}/desactivar', 'desactivar')->name('desactivar');
                Route::post('/{tipo}/procesos', 'aplicar')->name('procesos.aplicar');
                Route::patch('/{tipo}/procesos/{proceso}/retirar', 'retirar')->name('procesos.retirar');
            });

        Route::middleware('can:viewAny,'.Activo::class)->prefix('activos')->name('activos.')
            ->whereNumber('activo')->controller(ActivoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{activo}', 'show')->name('show');
                Route::get('/{activo}/editar', 'edit')->name('edit');
                Route::put('/{activo}', 'update')->name('update');
                Route::patch('/{activo}/activar', 'activar')->name('activar');
                Route::patch('/{activo}/desactivar', 'desactivar')->name('desactivar');
            });

        require __DIR__.'/indisponibilidad.php';

        // Fase 4 (D-03/D-08): medidores, lecturas y alertas de condición. La consulta sigue la visibilidad del activo;
        // registrar, revisar, corregir y decidir se autorizan en las acciones (MedidorPolicy, LecturaMedidorPolicy,
        // AlertaCondicionPolicy). Un ID ajeno responde 403/404; nada se elimina.
        Route::middleware('can:viewAny,'.Activo::class)->whereNumber(['activo', 'medidor', 'lectura', 'alerta'])->group(function () {
            Route::controller(MedicionController::class)->group(function () {
                Route::get('/activos/{activo}/medicion', 'show')->name('medicion.show');
                Route::post('/activos/{activo}/medidores', 'storeMedidor')->name('medidores.store');
                Route::get('/medidores/{medidor}', 'editMedidor')->name('medidores.edit');
                Route::put('/medidores/{medidor}', 'updateMedidor')->name('medidores.update');
                Route::patch('/medidores/{medidor}/retirar', 'retirarMedidor')->name('medidores.retirar');
                Route::post('/medidores/{medidor}/sustituir', 'sustituir')->name('medidores.sustituir');
                Route::get('/medidores/{medidor}/lecturas/crear', 'createLectura')->name('lecturas.create');
                Route::post('/medidores/{medidor}/lecturas', 'storeLectura')->name('lecturas.store');
            });
            Route::controller(LecturaController::class)->prefix('lecturas')->name('lecturas.')->group(function () {
                Route::get('/revision', 'revision')->name('revision');
                Route::get('/{lectura}', 'show')->name('show');
                Route::patch('/{lectura}/revisar', 'revisar')->name('revisar');
                Route::post('/{lectura}/corregir', 'corregir')->name('corregir');
            });
            Route::controller(AlertaCondicionController::class)->prefix('alertas-condicion')->name('alertas-condicion.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/{alerta}', 'show')->name('show');
                Route::post('/{alerta}/seguimientos', 'anotar')->name('anotar');
                Route::patch('/{alerta}/decidir', 'decidir')->name('decidir');
            });
        });
        // D-03 §2.2: catálogo de variables y unidades de medición, solo Administrador.
        Route::middleware('can:viewAny,'.VariableMedicion::class)->prefix('variables-medicion')->name('variables-medicion.')
            ->whereNumber('variable')->controller(VariableMedicionController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{variable}/editar', 'edit')->name('edit');
                Route::put('/{variable}', 'update')->name('update');
                Route::patch('/{variable}/activar', 'activar')->name('activar');
                Route::patch('/{variable}/desactivar', 'desactivar')->name('desactivar');
            });

        // Proveedores y contratistas; cada acción vuelve a comprobar su Policy.
        Route::middleware('can:viewAny,'.Proveedor::class)->prefix('proveedores')->name('proveedores.')
            ->controller(ProveedorController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{proveedor}', 'show')->whereNumber('proveedor')->name('show');
                Route::get('/{proveedor}/editar', 'edit')->whereNumber('proveedor')->name('edit');
                // B-31 (opción B): acto administrativo de alcance sobre históricos; no da acceso a la ficha (B-23).
                Route::get('/{proveedor}/alcance', [RegularizacionAlcanceProveedorController::class, 'edit'])
                    ->whereNumber('proveedor')->name('alcance.edit');
                Route::patch('/{proveedor}/alcance', [RegularizacionAlcanceProveedorController::class, 'update'])
                    ->whereNumber('proveedor')->middleware('throttle:seguimiento')->name('alcance.update');
                Route::put('/{proveedor}', 'update')->whereNumber('proveedor')->name('update');
                Route::patch('/{proveedor}/desactivar', 'desactivar')->whereNumber('proveedor')->name('desactivar');
                Route::post('/{proveedor}/documentos', 'documento')->whereNumber('proveedor')->middleware('throttle:seguimiento')->name('documentos.store');
                Route::get('/{proveedor}/documentos/{documento}', 'descargar')->whereNumber(['proveedor', 'documento'])->name('documentos.descargar');
                Route::post('/{proveedor}/homologaciones', [HomologacionController::class, 'solicitar'])
                    ->whereNumber('proveedor')->name('homologaciones.solicitar');
                Route::patch('/{proveedor}/homologaciones/{solicitud}', [HomologacionController::class, 'decidir'])
                    ->whereNumber(['proveedor', 'solicitud'])->name('homologaciones.decidir');
            });

        Route::middleware('can:presupuestos.administrar')->prefix('catalogos-presupuestarios')->name('catalogos-presupuestarios.')
            ->controller(CatalogoPresupuestarioController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::patch('/monedas/{moneda}', 'monedaEstado')->whereNumber('moneda')->name('monedas.estado');
                Route::patch('/categorias/{categoria}', 'categoriaEstado')->whereNumber('categoria')->name('categorias.estado');
                Route::put('/monedas/{moneda}', 'monedaActualizar')->whereNumber('moneda')->name('monedas.update');
                Route::put('/categorias/{categoria}', 'categoriaActualizar')->whereNumber('categoria')->name('categorias.update');
            });

        // Fase 5: mejoras complementarias (Gantt, QR, centro de mando e inspecciones), en archivo propio para
        // limitar conflictos con los desarrollos paralelos. Hereda auth, cuenta activa y sesión de este grupo.
        require __DIR__.'/complementarias.php';

        // Orientación de infraestructura crítica y mantenimiento (infraestructuras, mantenimientos, tareas, presupuesto
        // anual, reportes por QR, matriz Excel, trabajo de hoy). Hereda auth, cuenta activa y sesión de este grupo.
        require __DIR__.'/infraestructura-mantenimiento.php';

        // Versión reducida, etapa 1b: organización por infraestructura y préstamos temporales de operadores.
        require __DIR__.'/organizacion.php';
        require __DIR__.'/finanzas.php';
        require __DIR__.'/proyectos-infraestructura.php';

        // Inventario de consumo (etapa 1): materiales, existencias, movimientos y consumo desde el trabajo.
        require __DIR__.'/inventario.php';

        // Adquisiciones (etapa 1): solicitudes de compra, órdenes de compra y recepciones.
        require __DIR__.'/adquisiciones.php';

        // Equipos de campo (etapa 1): Mi jornada, cronómetro de trabajo y tiempos registrados.
        require __DIR__.'/campo.php';

        // Documentos e informe PDF del activo.
        require __DIR__.'/activos-documentos.php';
    });
});

// Reporte público de fallas desde el QR del activo: sin sesión, token no enumerable y revocable, con límite de envíos.
Route::prefix('reportar')->name('reporte-publico.')->whereAlphaNumeric('token')->group(function () {
    Route::get('/{token}', [ReportePublicoController::class, 'formulario'])
        ->middleware('throttle:reporte-publico-consulta')->name('formulario');
    Route::post('/{token}', [ReportePublicoController::class, 'enviar'])
        ->middleware('throttle:reporte-publico-envio')->name('enviar');
    Route::get('/{token}/enviado', [ReportePublicoController::class, 'enviado'])
        ->middleware('throttle:reporte-publico-consulta')->name('enviado');
});

Route::get('/verificacion-github', function () {
    return response(
        'Laravel 12 - GitHub + Dploy - Version 3 OK',
        200
    )->header('Content-Type', 'text/plain');
});
