<?php

namespace App\Http\Controllers\Operaciones;

use App\Actions\Operaciones\ActualizarOperacion;
use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Operaciones\VerificarPlanificacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoReserva;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoTarea;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoAutorizacion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\ActualizarOperacionSolicitud;
use App\Http\Requests\Operaciones\CambiarEstadoOperacionSolicitud;
use App\Http\Requests\Operaciones\GuardarOperacionSolicitud;
use App\Http\Requests\Operaciones\ListarOperacionesSolicitud;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Evidencia;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\Recurso;
use App\Models\Tarea;
use App\Models\User;
use App\Queries\Despacho\ContextoDespacho;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Operaciones\HistorialAuditoriaOperacion;
use App\Queries\Operaciones\IncidenciasOrdenGeneral;
use App\Queries\Operaciones\IndependenciaRevisor;
use App\Queries\Operaciones\ListadoOperaciones;
use App\Queries\Operaciones\OpcionesContextoOrden;
use App\Queries\Operaciones\RequisitosOrden;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use App\Queries\Recursos\ImpactoCancelacion;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OperacionController extends Controller
{
    public function index(ListarOperacionesSolicitud $request, ListadoOperaciones $listado): View
    {
        $actor = $request->user();
        $filtros = $request->filtros();

        return view('operaciones.index', [
            'operaciones' => $listado->paginar($actor, $filtros),
            'contadores' => $listado->contadores($actor),
            'filtros' => $filtros,
            'estados' => EstadoOperacion::cases(),
            'prioridades' => Prioridad::cases(),
            'areas' => $listado->areasFiltrables($actor),
            'supervisores' => $listado->supervisoresFiltrables($actor),
        ]);
    }

    /**
     * M5.2: con ?desde=despacho se precarga el contexto elegido en F1.4. Se relee de la sesión y se revalida
     * completo (ContextoDespacho::resolver); la URL no lleva IDs. Nada se crea hasta confirmar el formulario.
     */
    public function create(Request $request, OpcionesContextoOrden $opciones, ContextoDespacho $despacho): View
    {
        Gate::authorize('create', Operacion::class);
        $actor = $request->user();
        $areas = $this->areasGestionables($actor);
        $operacion = (new Operacion)->forceFill([
            'prioridad' => Prioridad::Media,
            'supervisor_id' => $actor->rolDefinido() === Rol::Supervisor ? $actor->id : null,
        ]);

        $origen = null;
        if ($request->query('desde') === 'despacho') {
            $contexto = $despacho->resolver($actor, $request->session()->get(ContextoDespacho::SESION, []));
            $origen = ['valido' => $contexto['proceso'] !== null, 'plantilla' => $contexto['plantilla'], 'descripcion' => $contexto['descripcion'] !== null];
            if ($proceso = $contexto['proceso']) {
                $version = $contexto['plantilla']?->versionActual;
                $operacion->forceFill(array_filter([
                    'proceso_id' => $proceso->id,
                    'subarea_id' => $contexto['subareaEfectiva']?->id,
                    'activo_id' => $contexto['activo']?->id,
                    // Área del proceso solo si existe esa relación y la cuenta gestiona el área; nunca una arbitraria.
                    'area_id' => $proceso->area_id !== null && $areas->contains('id', $proceso->area_id) ? $proceso->area_id : null,
                    // Plantilla: sugiere nombre y objetivo de la versión vigente. Descripción libre: solo la descripción.
                    'nombre' => $version ? mb_substr($version->nombre, 0, 150) : null,
                    'objetivo' => $version?->objetivo ? mb_substr($version->objetivo, 0, 2000) : null,
                    'descripcion' => $contexto['descripcion'],
                ], fn ($valor) => $valor !== null));
            }
        }

        return view('operaciones.crear', [
            'operacion' => $operacion,
            'areas' => $areas,
            'supervisores' => $this->supervisoresConAreas(),
            'prioridades' => Prioridad::cases(),
            'contexto' => $opciones->para($actor),
            'contextoEditable' => true,
            'origen' => $origen,
            'tokenEnvio' => (string) Str::uuid(),
        ]);
    }

    public function store(GuardarOperacionSolicitud $request, CrearOperacion $crear): RedirectResponse
    {
        $actor = $request->user();
        $operacion = $crear->ejecutar($actor, $request->datos(), $request->planificar(), $request->token());
        if (! $operacion->wasRecentlyCreated) {
            return redirect()->route('operaciones.show', $operacion)
                ->with('status', "La operación {$operacion->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
        }

        $mensaje = $request->planificar()
            ? "Operación {$operacion->codigo} registrada y planificada."
            : "Operación {$operacion->codigo} guardada como borrador.";
        // Plantilla elegida en el despacho: se continúa en el formulario de actividades, que la revalida.
        if ($request->plantillaSugerida() !== null && $operacion->proceso_id !== null && $actor->can('create', [Actividad::class, $operacion])) {
            return redirect()->route('actividades.create', ['operacion' => $operacion->id, 'plantilla' => $request->plantillaSugerida()])
                ->with('status', $mensaje.' Registra ahora la actividad del catálogo elegida en el despacho.');
        }

        return redirect()->route('operaciones.show', $operacion)->with('status', $mensaje);
    }

    public function show(Request $request, Operacion $operacion, HistorialAuditoriaOperacion $historial,
        AutorizacionOrden $autorizacion, VerificarPlanificacion $planificacion, RequisitosOrden $requisitos, ImpactoCancelacion $impacto): View
    {
        Gate::authorize('view', $operacion);
        $actor = $request->user();
        $operacion->load(['area:id,codigo,nombre,activo', 'supervisor:id,name,cargo,activo', 'creadoPor:id,name',
            'proceso:id,codigo,nombre,activo', 'subarea:id,proceso_id,codigo,nombre,activo', 'activo:id,codigo,nombre,activo,estado_tecnico',
            'ocurrenciaPreventiva:id,plan_mantenimiento_id,operacion_id,fecha_programada', 'ocurrenciaPreventiva.plan:id,codigo,proceso_id',
            'ordenCorrectiva.reportadoPor:id,name', 'ordenCorrectiva.ticket', 'proyecto.operacion']);

        // M5.3: estado de autorización derivado de la última solicitud técnica y de la huella vigente.
        // M10.1: las solicitudes presupuestarias se consultan en el presupuesto; este panel muestra solo las técnicas.
        $solicitudes = $operacion->solicitudesAutorizacion()->where('tipo', TipoAutorizacion::Tecnica->value)->with(['solicitante:id,name', 'decisor:id,name'])
            ->orderByDesc('numero')->get();
        $ultima = $solicitudes->first(fn ($s) => $s->tipo === TipoAutorizacion::Tecnica);
        $huella = $autorizacion->huellaActual($operacion);
        $estadoAutorizacion = $autorizacion->estado($operacion, $ultima, $huella);
        // Tras un rechazo solo se vuelve a solicitar con el alcance modificado (lo exige también la acción).
        $rechazoVigente = $estadoAutorizacion === EstadoAutorizacion::Rechazada && $ultima->huella === $huella;
        $puedeSolicitar = $actor->can('solicitarAutorizacion', $operacion)
            && in_array($operacion->estado, AutorizacionOrden::ESTADOS_SOLICITABLES, true) && ! $rechazoVigente
            && in_array($estadoAutorizacion, [EstadoAutorizacion::SinSolicitar, EstadoAutorizacion::Devuelta, EstadoAutorizacion::Desactualizada, EstadoAutorizacion::Rechazada], true);
        $puedeDecidir = $ultima?->estado === EstadoSolicitudAutorizacion::Pendiente && $estadoAutorizacion === EstadoAutorizacion::Pendiente
            && $actor->can('decidirAutorizacion', $operacion);

        // M5.4: ejecución, recepción técnica y cierre. Las acciones vuelven a evaluar todo con la orden bloqueada.
        $recepciones = $operacion->recepciones()->with(['solicitante:id,name', 'decisor:id,name'])->orderByDesc('numero')->get();
        $ultimaRecepcion = $recepciones->first();
        $recepcionPendiente = $ultimaRecepcion?->estado === EstadoRecepcion::Pendiente ? $ultimaRecepcion : null;
        $iniciada = in_array($operacion->estado, [EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision, EstadoOperacion::Finalizada], true);
        $requisitosCierre = $operacion->estado === EstadoOperacion::EnRevision ? $requisitos->cierreTecnico($operacion) : [];
        $puedeDecidirRecepcion = $recepcionPendiente !== null && $actor->can('decidirRecepcion', $operacion);
        // B-11: la vista explica el impedimento; DecidirRecepcion vuelve a comprobarlo con la orden bloqueada.
        $independencia = app(IndependenciaRevisor::class);
        $participantesRecepcion = $recepcionPendiente !== null ? $independencia->participantes($operacion) : null;
        $impedimentoRevisor = $puedeDecidirRecepcion
            ? $independencia->impedimento($actor, $operacion, $recepcionPendiente, $participantesRecepcion) : null;

        // M9.4 (privacidad): solo se individualizan las reservas cuyo recurso la cuenta puede consultar (mismo criterio
        // que RecursoPolicy::view). Las demás no llegan a la vista: solo cuentan en los totales globales. La integridad
        // (cancelación y cierre) evalúa siempre todas las reservas, sin este filtro.
        $reservas = $operacion->reservas()->visiblePara($actor)
            ->whereIn('recurso_id', Recurso::query()->visiblePara($actor)->select('recursos.id'))
            ->with(['recurso:id,codigo,nombre,tipo,unidad,area_id', 'actividad:id,codigo'])
            ->orderByRaw('case when estado in (?, ?) then 0 else 1 end', [EstadoReserva::EnUso->value, EstadoReserva::Reservada->value])
            ->orderBy('inicio')->orderBy('id')->get();
        $impactoCancelacion = $impacto->deOperacion($operacion);
        $vigentesVisibles = $reservas->filter(fn ($r) => in_array($r->estado->value, EstadoReserva::valoresVigentes(), true))->count();

        // M10.1: resumen del presupuesto solo para quien puede consultarlo (el Operador no ve importes).
        $presupuestoResumen = null;
        if ($actor->can('verPresupuesto', $operacion) && ($presupuesto = $operacion->presupuesto()->with(['moneda:id,codigo', 'versionVigente', 'versionAutorizada'])->first())) {
            // M10.3: gasto confirmado neto de la orden (M6/M7 reutilizan su orden: no se registra de nuevo desde el ticket o el activo).
            $presupuestoResumen = ['moneda' => $presupuesto->moneda->codigo, 'vigente' => $presupuesto->versionVigente, 'autorizada' => $presupuesto->versionAutorizada,
                'gastado' => app(GastosReales::class)->totalOrden($operacion->id), 'pagado' => app(PagosRealizados::class)->totalOrden($operacion->id),
                'pendiente_pago' => app(PagosRealizados::class)->pendienteOrden($operacion->id)];
        }

        return view('operaciones.show', [
            'operacion' => $operacion,
            'presupuestoResumen' => $presupuestoResumen,
            // M6.3: intervención técnica con sus revisiones; evidencias solo de actividades que la cuenta puede consultar.
            'intervencion' => $operacion->intervencion()->with(['ejecutor:id,name', 'activo:id,codigo,nombre,activo,proceso_id',
                'revisiones' => fn ($q) => $q->with('autor:id,name')->orderByDesc('numero')])->first(),
            'evidenciasVisibles' => Evidencia::query()->whereIn('actividad_id', $operacion->actividades()->visiblePara($actor)->select('id'))
                ->with('actividad:id,codigo')->orderBy('id')->get(['id', 'actividad_id', 'nombre_original', 'created_at']),
            'puedeRegistrarIntervencion' => $actor->can('registrarIntervencion', $operacion),
            'resumenEjecucion' => $requisitos->resumen($operacion),
            'requisitosEjecucion' => $operacion->estado === EstadoOperacion::EnEjecucion ? $requisitos->ejecucion($operacion) : [],
            'requisitosCierre' => $requisitosCierre,
            'requisitoFinanciero' => $iniciada ? $requisitos->financiero($operacion) : null,
            'recepciones' => $recepciones,
            'recepcionPendiente' => $recepcionPendiente,
            'conformidadVigente' => $requisitos->conformidadVigente($operacion, $ultimaRecepcion),
            'puedeSolicitarRecepcion' => $actor->can('solicitarRecepcion', $operacion),
            // Separación de funciones visible: quien solicitó la recepción no ve el formulario de decisión.
            'puedeDecidirRecepcion' => $puedeDecidirRecepcion && $impedimentoRevisor === null,
            'decideSuPropiaRecepcion' => $puedeDecidirRecepcion && (int) $recepcionPendiente->solicitada_por_id === $actor->id,
            'impedimentoRevisor' => $impedimentoRevisor,
            'revisoresDisponibles' => $recepcionPendiente !== null
                ? $this->revisoresElegibles($operacion, $recepcionPendiente, $participantesRecepcion) : null,
            // B-13: incidencias asociadas a una orden general o preventiva (consulta y gestión desde el expediente del ticket).
            'incidenciasOrden' => app(IncidenciasOrdenGeneral::class)->paraVista($operacion, $actor),
            'estadoAutorizacion' => $estadoAutorizacion,
            'solicitudes' => $solicitudes,
            'ultimaSolicitud' => $ultima,
            'rechazoVigente' => $rechazoVigente,
            'puedeSolicitar' => $puedeSolicitar,
            'incumplimientosPlanificacion' => $puedeSolicitar ? $planificacion->incumplimientos($operacion) : [],
            // Separación de funciones visible: quien envió la solicitud no ve el formulario de decisión.
            'puedeDecidir' => $puedeDecidir && (int) $ultima->solicitada_por_id !== $actor->id,
            'decideSuPropiaSolicitud' => $puedeDecidir && (int) $ultima->solicitada_por_id === $actor->id,
            'impedimentoInicio' => $operacion->estado === EstadoOperacion::Planificada ? $autorizacion->impedimentoParaIniciar($operacion) : null,
            'impedimentoContinuar' => in_array($operacion->estado, [EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision], true)
                ? $autorizacion->impedimentoParaContinuar($operacion) : null,
            'responsablesActividades' => $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
                ->with('responsable:id,name')->get(['id', 'responsable_id'])->pluck('responsable.name')->filter()->unique()->sort()->values(),
            'tareasVigentes' => Tarea::query()->whereIn('actividad_id', $operacion->actividades()->select('id'))->where('estado', '!=', EstadoTarea::Cancelada->value)->count(),
            // M5.2: el contexto se muestra a quien puede consultar el proceso (también si está inactivo); al resto
            // solo se le indica que existe, sin nombres de procesos ajenos.
            'verContexto' => $operacion->proceso !== null && $actor->can('view', $operacion->proceso),
            // Avance sobre todas las actividades; la lista muestra solo las que la cuenta puede consultar.
            'avance' => $operacion->avance(),
            'actividadesVigentes' => $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->count(),
            'actividades' => $operacion->actividades()->visiblePara($actor)->conAvance()
                ->with(['responsable:id,name', 'plantillaCatalogo:id,codigo', 'versionCatalogo:id,numero'])->orderBy('fecha_inicio')->orderBy('id')
                ->get(['id', 'codigo', 'operacion_id', 'nombre', 'responsable_id', 'prioridad', 'estado', 'avance_manual', 'fecha_inicio', 'fecha_limite',
                    'catalogo_actividad_id', 'version_catalogo_actividad_id']),
            // Motivos que impiden finalizar, para explicarlos junto al botón (la acción vuelve a comprobarlos).
            // Reservas de recursos que la cuenta puede consultar (M5); se gestionan desde el detalle del recurso.
            'reservas' => $reservas,
            // M9.4 (RF-077): efecto de cancelar sobre todas las reservas vigentes (no solo las visibles), sin identidades.
            'impactoCancelacion' => $impactoCancelacion,
            'reservasVigentesNoVisibles' => max(0, $impactoCancelacion['por_cancelar'] + $impactoCancelacion['pendientes_devolucion'] - $vigentesVisibles),
            // Como VerificarCierreOperacion: la finalización exige también el control financiero (M10).
            'bloqueosCierre' => array_map(fn (RequisitoCierre $r) => $r->detalle, RequisitosOrden::incumplidos(
                $requisitosCierre === [] ? [] : [...$requisitosCierre, $requisitos->financiero($operacion)])),
            'transiciones' => $operacion->transiciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'reprogramaciones' => $operacion->reprogramaciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'historial' => $actor->can('verHistorial', $operacion) ? $historial->recientes($operacion, lector: $actor) : null,
        ]);
    }

    public function edit(Request $request, Operacion $operacion, OpcionesContextoOrden $opciones): View
    {
        Gate::authorize('update', $operacion);
        $actor = $request->user();
        $borrador = $operacion->estado === EstadoOperacion::Borrador;
        $operacion->load(['proceso:id,codigo,nombre,area_id,activo', 'subarea:id,proceso_id,codigo,nombre,activo',
            'activo:id,proceso_id,subarea_id,codigo,nombre,estado_tecnico,activo']);
        // M8.1: en la orden central de un proyecto, el contexto no se edita aquí (ActualizarOperacion lo impone igualmente).
        $proyectoCentral = $operacion->proyecto()->first(['id', 'codigo', 'operacion_id']);
        $editable = $proyectoCentral === null && $opciones->editable($operacion);

        return view('operaciones.editar', [
            'proyectoCentral' => $proyectoCentral,
            'operacion' => $operacion,
            // Fuera de borrador el área es fija: solo se ofrecen supervisores de esa área.
            'areas' => $borrador && $proyectoCentral === null ? $this->areasGestionables($actor) : collect([$operacion->area]),
            'supervisores' => $this->supervisoresConAreas($borrador ? null : (int) $operacion->area_id),
            'prioridades' => Prioridad::cases(),
            // Si el contexto no es editable, el formulario no envía sus campos y la orden lo conserva.
            'contexto' => $editable ? $opciones->para($actor, $operacion) : null,
            'contextoEditable' => $editable,
            'origen' => null,
        ]);
    }

    public function update(ActualizarOperacionSolicitud $request, Operacion $operacion, ActualizarOperacion $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $operacion, $request->datos(), $request->motivoReprogramacion());

        return redirect()->route('operaciones.show', $operacion)->with('status', 'Operación actualizada correctamente.');
    }

    public function cambiarEstado(CambiarEstadoOperacionSolicitud $request, Operacion $operacion, CambiarEstadoOperacion $cambiar): RedirectResponse
    {
        $operacion = $cambiar->ejecutar($request->user(), $operacion, $request->destino(), $request->motivo());

        return redirect()->route('operaciones.show', $operacion)
            ->with('status', $cambiar->sinCambios
                ? "La operación {$operacion->codigo} ya estaba cancelada: no se registraron cambios."
                : "La operación {$operacion->codigo} ahora está «{$operacion->estado->etiqueta()}».");
    }

    /**
     * M5.4: revisores que podrían decidir la recepción pendiente (aprobadores designados del área que cumplen la
     * separación de funciones). Solo se informa cuántos hay, para avisar si falta designar uno válido.
     */
    private function revisoresElegibles(Operacion $operacion, RecepcionOrden $recepcion, array $participantes): int
    {
        $independencia = app(IndependenciaRevisor::class);

        return $operacion->area->aprobadores()->wherePivot('activo', true)->where('users.activo', true)
            ->where('users.rol', Rol::Supervisor->value)->whereKeyNot((int) $recepcion->solicitada_por_id)->get(['users.id', 'users.rol', 'users.activo'])
            ->filter(fn (User $revisor) => Gate::forUser($revisor)->allows('decidirRecepcion', $operacion)
                && $independencia->impedimento($revisor, $operacion, $recepcion, $participantes) === null)->count();
    }

    /** Áreas activas en las que la cuenta puede crear o mover operaciones. */
    private function areasGestionables(User $actor): Collection
    {
        return Area::query()->where('activo', true)
            ->when($actor->rolDefinido() !== Rol::Administrador, fn ($q) => $q->whereIn('id', $actor->idsAreasSupervisadas() ?: [0]))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    /** Supervisores activos con sus áreas activas a cargo y sus procesos asignados vigentes (para filtrar en el formulario). */
    private function supervisoresConAreas(?int $area = null): Collection
    {
        return User::query()->where('rol', Rol::Supervisor->value)->where('activo', true)
            ->whereHas('areasSupervisadas', fn ($q) => $q->where('areas.activo', true)->when($area, fn ($q) => $q->whereKey($area)))
            ->with(['areasSupervisadas' => fn ($q) => $q->where('areas.activo', true)->select('areas.id'),
                'procesos' => fn ($q) => $q->wherePivot('activo', true)->select('procesos.id')])
            ->orderBy('name')->get(['id', 'name', 'cargo']);
    }
}
