<?php

use App\Http\Controllers\Acceso\ContrasenaController;
use App\Http\Controllers\Acceso\DesafioDosPasosController;
use App\Http\Controllers\Acceso\InvitacionController;
use App\Http\Controllers\Acceso\SesionController;
use App\Http\Controllers\Actividades\ActividadController;
use App\Http\Controllers\Actividades\SeguimientoActividadController;
use App\Http\Controllers\Actividades\TareaController;
use App\Http\Controllers\Activos\ActivoController;
use App\Http\Controllers\Activos\TipoActivoController;
use App\Http\Controllers\Areas\AprobadorAreaController;
use App\Http\Controllers\Areas\AreaController;
use App\Http\Controllers\Calendario\CalendarioController;
use App\Http\Controllers\Catalogo\AplicacionCatalogoController;
use App\Http\Controllers\Catalogo\CatalogoActividadController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Despacho\DespachoController;
use App\Http\Controllers\Mantenimiento\CorrectivoController;
use App\Http\Controllers\Mantenimiento\IntervencionController;
use App\Http\Controllers\Mantenimiento\PlanMantenimientoController;
use App\Http\Controllers\Mantenimientos\ReportePublicoController;
use App\Http\Controllers\Medicion\AlertaCondicionController;
use App\Http\Controllers\Medicion\LecturaController;
use App\Http\Controllers\Medicion\MedicionController;
use App\Http\Controllers\Medicion\VariableMedicionController;
use App\Http\Controllers\Notificaciones\NotificacionController;
use App\Http\Controllers\Operaciones\AutorizacionOperacionController;
use App\Http\Controllers\Operaciones\OperacionController;
use App\Http\Controllers\Operaciones\RecepcionOperacionController;
use App\Http\Controllers\Perfil\DosPasosController;
use App\Http\Controllers\Perfil\PerfilController;
use App\Http\Controllers\Presupuestos\AjustePoscierreController;
use App\Http\Controllers\Presupuestos\CatalogoPresupuestarioController;
use App\Http\Controllers\Presupuestos\CompromisoController;
use App\Http\Controllers\Presupuestos\ConciliacionController;
use App\Http\Controllers\Presupuestos\DesignacionEconomicaController;
use App\Http\Controllers\Presupuestos\EvidenciaCorreccionController;
use App\Http\Controllers\Presupuestos\GastoController;
use App\Http\Controllers\Presupuestos\PagoController;
use App\Http\Controllers\Presupuestos\PresupuestoController;
use App\Http\Controllers\Presupuestos\ReaperturaCierreController;
use App\Http\Controllers\Procesos\AccesoProcesoController;
use App\Http\Controllers\Procesos\ProcesoController;
use App\Http\Controllers\Procesos\SubareaController;
use App\Http\Controllers\Proyectos\AsignacionEjecutorController;
use App\Http\Controllers\Proyectos\ContratoController;
use App\Http\Controllers\Proyectos\DesignacionContractualController;
use App\Http\Controllers\Proyectos\EntregableController;
use App\Http\Controllers\Proyectos\GarantiaController;
use App\Http\Controllers\Proyectos\HitoController;
use App\Http\Controllers\Proyectos\HomologacionController;
use App\Http\Controllers\Proyectos\ProveedorController;
use App\Http\Controllers\Proyectos\ProyectoController;
use App\Http\Controllers\Proyectos\RecepcionEntregableController;
use App\Http\Controllers\Proyectos\RegularizacionAlcanceProveedorController;
use App\Http\Controllers\Proyectos\VinculoTicketProyectoController;
use App\Http\Controllers\Recursos\RecursoController;
use App\Http\Controllers\Recursos\ReservaController;
use App\Http\Controllers\Reportes\ReporteController;
use App\Http\Controllers\Tendencias\TendenciaController;
use App\Http\Controllers\Tickets\DerivacionTicketController;
use App\Http\Controllers\Tickets\ResolucionTicketController;
use App\Http\Controllers\Tickets\SeguimientoTicketController;
use App\Http\Controllers\Tickets\TicketController;
use App\Http\Controllers\Usuarios\UsuarioController;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\Recurso;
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
        // Fase 1 (J): los indicadores anteriores del panel (M11.1) se conservan en una página secundaria.
        Route::get('/panel/indicadores', [DashboardController::class, 'indicadores'])->name('panel.indicadores');
        // M11.2: calendario institucional (solo lectura; el alcance lo aplica la consulta) y notificaciones internas propias.
        Route::get('/calendario', [CalendarioController::class, 'index'])->name('calendario');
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
        // M11.4: tendencias e indicadores históricos (solo lectura; sin endpoint JSON, gráficas SVG del servidor).
        Route::get('/tendencias', [TendenciaController::class, 'index'])->name('tendencias.index');
        Route::middleware('can:viewAny,'.Ticket::class)->prefix('tickets')->name('tickets.')
            ->controller(TicketController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{ticket}', 'show')->whereNumber('ticket')->name('show');
                Route::patch('/{ticket}/clasificar', 'clasificar')->whereNumber('ticket')->name('clasificar');
                Route::patch('/{ticket}/asignar', 'asignar')->whereNumber('ticket')->name('asignar');
            });
        Route::middleware('can:viewAny,'.Ticket::class)->prefix('tickets')->name('tickets.')
            ->controller(SeguimientoTicketController::class)->group(function () {
                Route::patch('/{ticket}/iniciar-atencion', 'iniciar')->whereNumber('ticket')->name('iniciar-atencion');
                Route::post('/{ticket}/seguimientos', 'store')->whereNumber('ticket')->middleware('throttle:seguimiento')->name('seguimientos.store');
                Route::get('/{ticket}/seguimientos/{seguimiento}/evidencias/{evidencia}', 'descargar')
                    ->whereNumber(['ticket', 'seguimiento', 'evidencia'])->name('evidencias.show');
            });
        Route::post('/tickets/{ticket}/derivar-correctivo', [DerivacionTicketController::class, 'store'])
            ->whereNumber('ticket')->middleware(['can:viewAny,'.Ticket::class, 'throttle:seguimiento'])->name('tickets.derivar-correctivo');
        Route::post('/tickets/{ticket}/proyecto', [VinculoTicketProyectoController::class, 'store'])
            ->whereNumber('ticket')->middleware(['can:viewAny,'.Ticket::class, 'throttle:seguimiento'])->name('tickets.proyecto.store');
        Route::delete('/tickets/{ticket}/proyecto', [VinculoTicketProyectoController::class, 'destroy'])
            ->whereNumber('ticket')->middleware(['can:viewAny,'.Ticket::class, 'throttle:seguimiento'])->name('tickets.proyecto.destroy');
        require __DIR__.'/tickets-ordenes.php';
        require __DIR__.'/tickets-rectificaciones.php';
        Route::middleware('can:viewAny,'.Ticket::class)->prefix('tickets')->name('tickets.')
            ->controller(ResolucionTicketController::class)->whereNumber(['ticket', 'resolucion'])->group(function () {
                Route::post('/{ticket}/resoluciones', 'proponer')->middleware('throttle:seguimiento')->name('resoluciones.store');
                Route::patch('/{ticket}/resoluciones/{resolucion}/verificar', 'decidir')->name('resoluciones.verificar');
                Route::patch('/{ticket}/reabrir', 'reabrir')->name('reabrir');
            });
        require __DIR__.'/tickets-ciclo.php';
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
        Route::middleware('can:viewAny,'.Proceso::class)->prefix('despacho')->controller(DespachoController::class)->group(function () {
            Route::get('/', 'index')->name('despacho');
            Route::post('/', 'seleccionar')->name('despacho.seleccionar');
            Route::post('/reiniciar', 'reiniciar')->name('despacho.reiniciar');
        });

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
        Route::middleware('can:usuarios.administrar')->prefix('designaciones-economicas')->name('designaciones-economicas.')
            ->controller(DesignacionEconomicaController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::patch('/{designacion}/revocar', 'revocar')->whereNumber('designacion')->name('revocar');
            });
        Route::middleware('can:usuarios.administrar')->prefix('designaciones-contractuales')->name('designaciones-contractuales.')
            ->controller(DesignacionContractualController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::patch('/{designacion}/revocar', 'revocar')->whereNumber('designacion')->name('revocar');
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

        // F1.3 (M4): catálogo de actividades. Administrador gestiona; los demás consultan las plantillas con
        // reglas en procesos asignados (CatalogoActividadPolicy y CatalogoActividad::visiblePara).
        Route::middleware('can:viewAny,'.CatalogoActividad::class)->prefix('catalogo-actividades')->name('catalogo.')
            ->whereNumber(['plantilla', 'numero', 'aplicacion'])->group(function () {
                Route::controller(CatalogoActividadController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/crear', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{plantilla}', 'show')->name('show');
                    Route::get('/{plantilla}/versiones/{numero}', 'version')->name('version');
                    Route::get('/{plantilla}/editar', 'edit')->name('edit');
                    Route::put('/{plantilla}', 'update')->name('update');
                    Route::patch('/{plantilla}/activar', 'activar')->name('activar');
                    Route::patch('/{plantilla}/desactivar', 'desactivar')->name('desactivar');
                });
                Route::controller(AplicacionCatalogoController::class)->group(function () {
                    Route::post('/{plantilla}/aplicaciones', 'store')->name('aplicaciones.store');
                    Route::patch('/{plantilla}/aplicaciones/{aplicacion}/retirar', 'retirar')->name('aplicaciones.retirar');
                    Route::patch('/{plantilla}/aplicaciones/{aplicacion}/reactivar', 'reactivar')->name('aplicaciones.reactivar');
                });
            });

        // M6.1: planes de mantenimiento preventivo. Consultan los cuatro roles según sus procesos asignados;
        // definen, editan, activan, suspenden y omiten ocurrencias solo los Supervisores de los procesos asignados de sus
        // áreas (B-30, decisión 5; PlanMantenimientoPolicy). El Administrador consulta.
        // No hay ruta de eliminación: los planes se desactivan y conservan su historial.
        Route::middleware('can:viewAny,'.PlanMantenimiento::class)->prefix('mantenimiento/planes')->name('planes.')
            ->whereNumber('plan')->controller(PlanMantenimientoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{plan}', 'show')->name('show');
                Route::get('/{plan}/editar', 'edit')->name('edit');
                Route::put('/{plan}', 'update')->name('update');
                Route::patch('/{plan}/activar', 'activar')->name('activar');
                Route::patch('/{plan}/desactivar', 'desactivar')->name('desactivar');
                // Fase 4 (D-08 §3.2): referencia de uso aprobada por el Supervisor del proceso.
                Route::post('/{plan}/referencia-uso', 'aprobarReferencia')->name('referencia');
                // M6.2: la ocurrencia se resuelve dentro de su plan (un ID ajeno responde 404).
                Route::patch('/{plan}/ocurrencias/{ocurrencia}/omitir', 'omitir')->name('ocurrencias.omitir')
                    ->whereNumber('ocurrencia')->scopeBindings();
            });

        // M6.4: necesidad de mantenimiento correctivo → orden M5 en borrador. Registran quienes pueden crear órdenes
        // (OperacionPolicy::create); la consulta y el ciclo de vida usan las rutas de operaciones.
        Route::middleware('can:create,'.Operacion::class)->prefix('mantenimiento/correctivos')->name('correctivos.')
            ->controller(CorrectivoController::class)->group(function () {
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->name('store');
            });

        // M8.2: catálogo institucional y contratos por proyecto; cada acción vuelve a comprobar su Policy.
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
        Route::middleware('can:viewAny,'.Contrato::class)->prefix('contratos')->name('contratos.')
            ->controller(ContratoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                // Fase 1 (F): «Nuevo contrato» desde el listado; elige el proyecto y abre el mismo formulario (borrador).
                Route::get('/nuevo', 'nuevo')->name('nuevo');
                Route::get('/proyectos/{proyecto}/registrar', 'create')->whereNumber('proyecto')->name('create');
                Route::post('/proyectos/{proyecto}', 'store')->whereNumber('proyecto')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{contrato}', 'show')->whereNumber('contrato')->name('show');
                Route::get('/{contrato}/editar', 'edit')->whereNumber('contrato')->name('edit');
                Route::put('/{contrato}', 'update')->whereNumber('contrato')->name('update');
                Route::patch('/{contrato}/estado', 'estado')->whereNumber('contrato')->name('estado');
                Route::post('/{contrato}/documentos', 'documento')->whereNumber('contrato')->middleware('throttle:seguimiento')->name('documentos.store');
                Route::get('/{contrato}/documentos/{documento}', 'descargar')->whereNumber(['contrato', 'documento'])->name('documentos.descargar');
            });
        Route::middleware('can:viewAny,'.Contrato::class)->prefix('contratos/{contrato}/garantias')->name('contratos.garantias.')
            ->whereNumber('contrato')->scopeBindings()->controller(GarantiaController::class)->group(function () {
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{garantia}', 'show')->whereNumber('garantia')->name('show');
                Route::get('/{garantia}/editar', 'edit')->whereNumber('garantia')->name('edit');
                Route::put('/{garantia}', 'update')->whereNumber('garantia')->name('update');
                Route::post('/{garantia}/documentos', 'documento')->whereNumber('garantia')->middleware('throttle:seguimiento')->name('documentos.store');
                Route::get('/{garantia}/documentos/{documento}', 'descargar')->whereNumber(['garantia', 'documento'])->name('documentos.descargar');
            });

        require __DIR__.'/contratos-obligaciones.php';

        // M8.1: proyectos sobre una orden central de M5. ProyectoPolicy y Proyecto::scopeVisiblePara aplican el alcance;
        // alta y edición reautorizan en la acción con filas bloqueadas.
        Route::middleware('can:viewAny,'.Proyecto::class)->prefix('proyectos')->name('proyectos.')
            ->controller(ProyectoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/registrar', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{proyecto}', 'show')->whereNumber('proyecto')->name('show');
                Route::get('/{proyecto}/editar', 'edit')->whereNumber('proyecto')->name('edit');
                Route::put('/{proyecto}', 'update')->whereNumber('proyecto')->name('update');
                Route::patch('/{proyecto}/cancelar', 'cancelar')->whereNumber('proyecto')->middleware('throttle:seguimiento')->name('cancelar');
                Route::patch('/{proyecto}/justificacion', 'justificar')->whereNumber('proyecto')->middleware('can:justificar,proyecto')->name('justificacion');
            });
        // M8.3: cronograma del proyecto. scopeBindings limita hito, entregable y asignación a su proyecto (un ID ajeno da
        // 404) y can:planificar se comprueba antes de validar; las acciones lo reevalúan sobre filas bloqueadas.
        Route::middleware('can:viewAny,'.Proyecto::class)->prefix('proyectos/{proyecto}')->whereNumber('proyecto')
            ->name('proyectos.')->scopeBindings()->group(function () {
                Route::controller(HitoController::class)->prefix('hitos')->name('hitos.')->group(function () {
                    Route::get('/registrar', 'create')->name('create');
                    Route::post('/', 'store')->middleware(['can:planificar,proyecto', 'throttle:seguimiento'])->name('store');
                    Route::get('/{hito}', 'show')->whereNumber('hito')->name('show');
                    Route::get('/{hito}/editar', 'edit')->whereNumber('hito')->name('edit');
                    Route::put('/{hito}', 'update')->whereNumber('hito')->middleware('can:planificar,proyecto')->name('update');
                    Route::patch('/{hito}/retirar', 'retirar')->whereNumber('hito')->middleware('can:planificar,proyecto')->name('retirar');
                });
                Route::controller(EntregableController::class)->name('entregables.')->group(function () {
                    Route::get('/hitos/{hito}/entregables/registrar', 'create')->whereNumber('hito')->name('create');
                    Route::post('/hitos/{hito}/entregables', 'store')->whereNumber('hito')->middleware(['can:planificar,proyecto', 'throttle:seguimiento'])->name('store');
                    Route::get('/entregables/{entregable}/editar', 'edit')->whereNumber('entregable')->name('edit');
                    Route::put('/entregables/{entregable}', 'update')->whereNumber('entregable')->middleware('can:planificar,proyecto')->name('update');
                    Route::patch('/entregables/{entregable}/retirar', 'retirar')->whereNumber('entregable')->middleware('can:planificar,proyecto')->name('retirar');
                });
                Route::controller(RecepcionEntregableController::class)->prefix('entregables/{entregable}')
                    ->whereNumber('entregable')->name('entregables.')->group(function () {
                        Route::get('/', 'show')->name('show');
                        Route::post('/presentaciones', 'presentar')->middleware('throttle:seguimiento')->name('presentaciones.store');
                        Route::patch('/presentaciones/{presentacion}/decision', 'decidir')->whereNumber('presentacion')->middleware('throttle:seguimiento')->name('presentaciones.decidir');
                        Route::get('/presentaciones/{presentacion}/evidencias/{evidencia}', 'descargar')
                            ->whereNumber(['presentacion', 'evidencia'])->name('evidencias.descargar');
                    });
                Route::controller(AsignacionEjecutorController::class)->name('asignaciones.')->group(function () {
                    Route::post('/entregables/{entregable}/asignaciones', 'store')->whereNumber('entregable')->middleware(['can:planificar,proyecto', 'throttle:seguimiento'])->name('store');
                    Route::patch('/asignaciones/{asignacion}/retirar', 'retirar')->whereNumber('asignacion')->middleware('can:planificar,proyecto')->name('retirar');
                });
            });

        // Operaciones: los cuatro roles consultan según su alcance; gestiona el Supervisor (B-30, sin Administrador).
        // OperacionPolicy y Operacion::scopeVisiblePara aplican el alcance en cada acción y consulta.
        Route::middleware('can:viewAny,'.Operacion::class)->prefix('operaciones')->name('operaciones.')
            ->controller(OperacionController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/crear', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{operacion}', 'show')->whereNumber('operacion')->name('show');
                Route::get('/{operacion}/editar', 'edit')->whereNumber('operacion')->name('edit');
                Route::put('/{operacion}', 'update')->whereNumber('operacion')->name('update');
                Route::patch('/{operacion}/estado', 'cambiarEstado')->whereNumber('operacion')->name('estado');
            });
        // M5.3: solicitudes de autorización. DecidirAutorizacion busca la solicitud dentro de su orden: un ID ajeno responde 404.
        Route::middleware('can:viewAny,'.Operacion::class)->prefix('operaciones')->name('operaciones.autorizaciones.')
            ->whereNumber(['operacion', 'solicitud'])->controller(AutorizacionOperacionController::class)->group(function () {
                Route::post('/{operacion}/autorizaciones', 'store')->name('store');
                Route::patch('/{operacion}/autorizaciones/{solicitud}', 'decidir')->name('decidir');
            });
        // M5.4: recepción técnica (conformidad). DecidirRecepcion busca la recepción dentro de su orden: un ID ajeno responde 404.
        Route::middleware('can:viewAny,'.Operacion::class)->prefix('operaciones')->name('operaciones.recepciones.')
            ->whereNumber(['operacion', 'recepcion'])->controller(RecepcionOperacionController::class)->group(function () {
                Route::post('/{operacion}/recepciones', 'store')->name('store');
                Route::patch('/{operacion}/recepciones/{recepcion}', 'decidir')->name('decidir');
            });

        // M10.1: presupuesto único de la orden. Versiones y partidas se buscan dentro del presupuesto de la orden
        // (un ID ajeno responde 404); las acciones reautorizan con la orden bloqueada. Decidir usa la ruta M5.3.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])->prefix('operaciones/{operacion}/presupuesto')
            ->name('operaciones.presupuesto.')->whereNumber(['operacion', 'version', 'partida'])->controller(PresupuestoController::class)->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/', 'store')->name('store');
                Route::post('/versiones', 'versionStore')->name('versiones.store');
                Route::patch('/versiones/{version}', 'update')->name('versiones.update');
                Route::post('/versiones/{version}/presentar', 'presentar')->name('versiones.presentar');
                Route::post('/versiones/{version}/partidas', 'partidaStore')->name('partidas.store');
                Route::put('/versiones/{version}/partidas/{partida}', 'partidaUpdate')->name('partidas.update');
                Route::delete('/versiones/{version}/partidas/{partida}', 'partidaDestroy')->name('partidas.destroy');
            });
        // M10.2: compromisos económicos; se buscan dentro del presupuesto de la orden (un ID ajeno responde 404).
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.gestionar'])->prefix('operaciones/{operacion}/presupuesto/compromisos')
            ->name('operaciones.presupuesto.compromisos.')->whereNumber(['operacion', 'compromiso'])->controller(CompromisoController::class)->group(function () {
                Route::post('/', 'store')->name('store');
                Route::post('/{compromiso}/activar', 'activar')->name('activar');
                Route::post('/{compromiso}/ajustes', 'ajustar')->name('ajustar');
                // D-14: el gestor solicita; un aprobador independiente autoriza.
                Route::post('/{compromiso}/cierre', 'cerrar')->name('cerrar');
                Route::post('/{compromiso}/cierres/{solicitud}/autorizar', 'autorizarCierre')->whereNumber('solicitud')->name('cierres.autorizar');
                Route::post('/{compromiso}/cierres/{solicitud}/retirar', 'retirarCierre')->whereNumber('solicitud')->name('cierres.retirar');
                Route::post('/{compromiso}/contrato', 'contrato')->name('contrato');
            });
        // M10.3: los IDs de gasto y comprobante se resuelven siempre dentro de la orden autorizada.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])->prefix('operaciones/{operacion}/presupuesto/gastos')
            ->name('operaciones.presupuesto.gastos.')->whereNumber(['operacion', 'gasto', 'comprobante'])->controller(GastoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('/{gasto}', 'show')->name('show');
                Route::put('/{gasto}', 'update')->name('update');
                Route::post('/{gasto}/confirmar', 'confirmar')->name('confirmar');
                // D-08: el gestor solicita la anulación; un revisor independiente la autoriza.
                Route::post('/{gasto}/anular', 'anular')->name('anular');
                Route::post('/{gasto}/anulaciones/{solicitud}/autorizar', 'autorizarAnulacion')->whereNumber('solicitud')->name('anulaciones.autorizar');
                Route::post('/{gasto}/anulaciones/{solicitud}/retirar', 'retirarAnulacion')->whereNumber('solicitud')->name('anulaciones.retirar');
                Route::post('/{gasto}/comprobantes', 'comprobante')->name('comprobantes.store');
                Route::get('/{gasto}/comprobantes/{comprobante}', 'descargar')->name('comprobantes.download');
            });
        // M10.4: los IDs de pago y comprobante se resuelven siempre dentro de la orden autorizada.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])->prefix('operaciones/{operacion}/presupuesto/pagos')
            ->name('operaciones.presupuesto.pagos.')->whereNumber(['operacion', 'pago', 'comprobante'])->controller(PagoController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('/{pago}', 'show')->name('show');
                Route::put('/{pago}', 'update')->name('update');
                Route::post('/{pago}/solicitar', 'solicitar')->name('solicitar');
                Route::post('/{pago}/solicitudes/{solicitud}/autorizar', 'autorizar')->whereNumber('solicitud')->name('autorizar');
                Route::post('/{pago}/registrar', 'registrar')->name('registrar');
                Route::post('/{pago}/cancelar', 'cancelar')->name('cancelar');
                Route::post('/{pago}/comprobantes', 'comprobante')->name('comprobantes.store');
                Route::get('/{pago}/comprobantes/{comprobante}', 'descargar')->name('comprobantes.download');
                // B-06: anulación acreditada y reintegros; el gestor solicita y un aprobador independiente autoriza.
                Route::post('/{pago}/anulaciones', 'solicitarAnulacion')->name('anulaciones.store');
                Route::post('/{pago}/anulaciones/{solicitud}/autorizar', 'autorizarAnulacion')->whereNumber('solicitud')->name('anulaciones.autorizar');
                Route::post('/{pago}/anulaciones/{solicitud}/retirar', 'retirarAnulacion')->whereNumber('solicitud')->name('anulaciones.retirar');
                Route::post('/{pago}/reintegros', 'solicitarReintegro')->name('reintegros.store');
                Route::post('/{pago}/reintegros/{reintegro}/autorizar', 'autorizarReintegro')->whereNumber('reintegro')->name('reintegros.autorizar');
                Route::post('/{pago}/reintegros/{reintegro}/retirar', 'retirarReintegro')->whereNumber('reintegro')->name('reintegros.retirar');
            });
        // B-06/B-07: evidencia privada de las correcciones económicas, resuelta dentro de la orden autorizada.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])
            ->get('operaciones/{operacion}/presupuesto/evidencias-correccion/{evidencia}', [EvidenciaCorreccionController::class, 'descargar'])
            ->whereNumber(['operacion', 'evidencia'])->name('operaciones.presupuesto.evidencias-correccion.download');
        // M10.5 UX-48: conciliación y solicitud de cierre financiero. B-08: confirmación por el conciliador designado e independiente.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])->prefix('operaciones/{operacion}/conciliacion')
            ->name('operaciones.conciliacion.')->whereNumber(['operacion', 'cierre'])->controller(ConciliacionController::class)->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/evaluaciones', 'evaluar')->name('evaluar');
                Route::post('/solicitudes', 'solicitar')->name('solicitar');
                Route::post('/solicitudes/{cierre}/retirar', 'retirar')->name('retirar');
                Route::post('/solicitudes/{cierre}/confirmar', 'confirmar')->name('confirmar');
                Route::post('/solicitudes/{cierre}/devolver', 'devolver')->name('devolver');
            });
        // B-08 (D-20/D-21): reapertura del cierre vigente como acto nuevo. D-22/D-23: ajustes posteriores al cierre
        // (bloqueados mientras D-23 no se ratifique). Cada Action reautoriza con la orden bloqueada.
        Route::middleware(['can:viewAny,'.Operacion::class, 'can:presupuestos.consultar'])->prefix('operaciones/{operacion}/conciliacion')
            ->name('operaciones.conciliacion.')->whereNumber(['operacion', 'cierre', 'reapertura', 'ajuste'])->group(function () {
                Route::post('/cierres/{cierre}/reaperturas', [ReaperturaCierreController::class, 'solicitar'])->name('reaperturas.store');
                Route::post('/reaperturas/{reapertura}/autorizar', [ReaperturaCierreController::class, 'autorizar'])->name('reaperturas.autorizar');
                Route::post('/reaperturas/{reapertura}/denegar', [ReaperturaCierreController::class, 'denegar'])->name('reaperturas.denegar');
                Route::post('/reaperturas/{reapertura}/retirar', [ReaperturaCierreController::class, 'retirar'])->name('reaperturas.retirar');
                Route::post('/ajustes', [AjustePoscierreController::class, 'solicitar'])->name('ajustes.store');
                Route::post('/ajustes/{ajuste}/autorizar', [AjustePoscierreController::class, 'autorizar'])->name('ajustes.autorizar');
                Route::post('/ajustes/{ajuste}/denegar', [AjustePoscierreController::class, 'denegar'])->name('ajustes.denegar');
                Route::post('/ajustes/{ajuste}/retirar', [AjustePoscierreController::class, 'retirar'])->name('ajustes.retirar');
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

        // M6.3: intervención técnica (una por orden). OperacionPolicy::registrarIntervencion limita al Operador responsable
        // de una actividad, con la orden en ejecución; GuardarIntervencion revalida con la orden bloqueada.
        Route::middleware('can:viewAny,'.Operacion::class)->prefix('operaciones')->name('operaciones.intervencion.')
            ->whereNumber('operacion')->controller(IntervencionController::class)->group(function () {
                Route::get('/{operacion}/intervencion/registrar', 'create')->name('create');
                Route::post('/{operacion}/intervencion', 'store')->middleware('throttle:seguimiento')->name('store');
                Route::get('/{operacion}/intervencion/corregir', 'edit')->name('edit');
                Route::put('/{operacion}/intervencion', 'update')->middleware('throttle:seguimiento')->name('update');
            });

        // Actividades y tareas: los cuatro roles consultan según su alcance; el Supervisor gestiona
        // (B-30, sin Administrador); el Operador ejecuta las suyas. ActividadPolicy y Actividad::scopeVisiblePara aplican
        // el alcance. Tareas y evidencias usan enlaces con alcance: un ID de otra actividad responde 404.
        Route::middleware('can:viewAny,'.Actividad::class)->prefix('actividades')->name('actividades.')
            ->whereNumber(['actividad', 'tarea', 'evidencia'])->group(function () {
                Route::controller(ActividadController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/crear', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{actividad}', 'show')->name('show');
                    Route::get('/{actividad}/editar', 'edit')->name('edit');
                    Route::put('/{actividad}', 'update')->name('update');
                    Route::patch('/{actividad}/estado', 'cambiarEstado')->name('estado');
                    Route::patch('/{actividad}/avance', 'avance')->name('avance');
                });
                Route::controller(TareaController::class)->scopeBindings()->group(function () {
                    Route::post('/{actividad}/tareas', 'store')->name('tareas.store');
                    Route::put('/{actividad}/tareas/{tarea}', 'update')->name('tareas.update');
                    Route::patch('/{actividad}/tareas/{tarea}/completar', 'completar')->name('tareas.completar');
                    Route::patch('/{actividad}/tareas/{tarea}/cancelar', 'cancelar')->name('tareas.cancelar');
                });
                Route::controller(SeguimientoActividadController::class)->scopeBindings()->group(function () {
                    Route::post('/{actividad}/notas', 'nota')->middleware('throttle:seguimiento')->name('notas.store');
                    Route::post('/{actividad}/evidencias', 'evidencia')->middleware('throttle:seguimiento')->name('evidencias.store');
                    Route::get('/{actividad}/evidencias/{evidencia}', 'descargar')->name('evidencias.show');
                });
            });

        // Recursos y reservas: los cuatro roles consultan según su alcance; Administrador y Supervisor
        // registran recursos y editan sus datos descriptivos; reservas, movimientos y disponibilidad son
        // solo del Supervisor del área custodia (B-30, RecursoPolicy::gestiona). RecursoPolicy, ReservaPolicy y los
        // scopes visiblePara aplican el alcance. Una reserva de otro recurso responde 404.
        Route::middleware('can:viewAny,'.Recurso::class)->prefix('recursos')->name('recursos.')
            ->whereNumber(['recurso', 'reserva'])->group(function () {
                Route::controller(RecursoController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/crear', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{recurso}', 'show')->name('show');
                    Route::get('/{recurso}/editar', 'edit')->name('edit');
                    Route::put('/{recurso}', 'update')->name('update');
                    // M9.1: inactivación con motivo; no hay eliminación física.
                    Route::patch('/{recurso}/inactivar', 'inactivar')->name('inactivar');
                });
                Route::controller(ReservaController::class)->scopeBindings()->group(function () {
                    Route::post('/{recurso}/reservas', 'store')->middleware('throttle:reservas')->name('reservas.store');
                    Route::patch('/{recurso}/reservas/{reserva}/activar', 'activar')->name('reservas.activar');
                    Route::patch('/{recurso}/reservas/{reserva}/liberar', 'liberar')->name('reservas.liberar');
                    Route::post('/{recurso}/reservas/{reserva}/devoluciones', 'devolver')->middleware('throttle:reservas')->name('reservas.devolver');
                    Route::patch('/{recurso}/reservas/{reserva}/cancelar', 'cancelar')->name('reservas.cancelar');
                });
            });

        // B-17: solicitudes pendientes; la aprobación institucional permanece bloqueada.
        require __DIR__.'/prestamos.php';

        // Fase 5: mejoras complementarias (Gantt, QR, centro de mando e inspecciones), en archivo propio para
        // limitar conflictos con los desarrollos paralelos. Hereda auth, cuenta activa y sesión de este grupo.
        require __DIR__.'/complementarias.php';

        // Orientación de infraestructura crítica y mantenimiento (infraestructuras, mantenimientos, tareas, presupuesto
        // anual, reportes por QR, matriz Excel, trabajo de hoy). Hereda auth, cuenta activa y sesión de este grupo.
        require __DIR__.'/infraestructura-mantenimiento.php';

        // Versión reducida, etapa 1b: organización por infraestructura y préstamos temporales de operadores.
        require __DIR__.'/organizacion.php';

        // Inventario de consumo (etapa 1): materiales, existencias, movimientos y consumo desde el trabajo.
        require __DIR__.'/inventario.php';

        // Adquisiciones (etapa 1): solicitudes de compra, órdenes de compra y recepciones.
        require __DIR__.'/adquisiciones.php';

        // Equipos de campo (etapa 1): Mi jornada, cronómetro de trabajo y tiempos registrados.
        require __DIR__.'/campo.php';

        // Plazos de atención de tickets (SLA, D-34 provisional).
        require __DIR__.'/sla.php';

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
