<?php

namespace App\Http\Controllers\Tickets;

use App\Models\EncuestaTicket;
use App\Actions\Tickets\AsignarTicket;
use App\Actions\Tickets\ClasificarTicket;
use App\Actions\Tickets\RegistrarTicket;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\AsignarTicketSolicitud;
use App\Http\Requests\Tickets\ClasificarTicketSolicitud;
use App\Http\Requests\Tickets\ListarTicketsSolicitud;
use App\Http\Requests\Tickets\RegistrarTicketSolicitud;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\ReportePublico;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Despacho\ContextoDespacho;
use App\Queries\Mantenimiento\OpcionesCorrectivo;
use App\Queries\Operaciones\IncidenciasOrdenGeneral;
use App\Queries\Tickets\BandejaTickets;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\ContinuidadTicket;
use App\Queries\Tickets\IndicadoresTicket;
use App\Queries\Tickets\SlaTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TicketController extends Controller
{
    public function index(ListarTicketsSolicitud $request): View
    {
        $f = $request->validated();
        $actor = $request->user();
        $verQr = $actor->can('viewAny', ReportePublico::class);
        // Fase 1 (D.1): bandeja única. Los filtros detallados existentes (y enlaces antiguos sin «bandeja») conservan
        // el listado de tickets internos; el formulario nuevo siempre envía «bandeja».
        $detallados = collect(['q', 'proceso_id', 'tipo', 'prioridad', 'estado', 'responsable_id', 'vista'])->contains(fn ($c) => isset($f[$c]));
        $bandeja = $f['bandeja'] ?? ($detallados ? 'internos' : 'todos');
        if ($bandeja === 'qr' && ! $verQr) {
            abort(403);
        }
        $porCalificar = Ticket::query()->where('creado_por_id', $actor->id)->where('estado', EstadoTicket::Cerrado->value)
            ->where('cerrado_at', '>=', now()->subDays(EncuestaTicket::DIAS_PARA_RESPONDER))->doesntHave('encuesta')->latest('cerrado_at')->limit(5)->get(['id', 'codigo', 'titulo']);
        if ($bandeja !== 'internos') {
            $elementos = app(BandejaTickets::class)->paginar($actor, $bandeja, $f['q'] ?? null, true, $verQr);
            // Plazos de atención (SLA, D-34 provisional) de los tickets internos de la página.
            $internos = collect($elementos->items())->where('origen', '!=', 'qr')->pluck('modelo')->filter(fn ($m) => $m instanceof Ticket);
            $internos->each(fn (Ticket $t) => $t->loadMissing(CiclosTicket::RELACIONES));
            $politicas = SlaTicket::politicas();
            $evaluador = app(SlaTicket::class);

            return view('tickets.index', [
                'bandeja' => $bandeja, 'verQr' => $verQr, 'filtros' => $f, 'elementos' => $elementos, 'porCalificar' => $porCalificar,
                'slas' => $internos->mapWithKeys(fn (Ticket $t) => [$t->id => $evaluador->evaluar($t, $politicas)]),
            ]);
        }
        $consulta = Ticket::query()->visiblePara($actor)->with(['proceso:id,codigo,nombre', 'activo:id,codigo,nombre',
            'creadoPor:id,name', 'responsable:id,name']);
        if ($f['q'] ?? null) {
            $q = addcslashes($f['q'], '%_\\');
            $consulta->where(fn ($b) => $b->where('codigo', 'like', "%{$q}%")
                ->orWhere('titulo', 'like', "%{$q}%"));
        }
        foreach (['proceso_id', 'tipo', 'prioridad', 'estado', 'responsable_id'] as $campo) {
            if (isset($f[$campo])) {
                $consulta->where($campo, $f[$campo]);
            }
        }
        if (($f['vista'] ?? null) === 'mios') {
            $consulta->where('creado_por_id', $actor->id);
        }
        if (($f['vista'] ?? null) === 'asignados') {
            $consulta->where('responsable_id', $actor->id);
        }

        $tickets = $consulta->orderByDesc('id')->paginate(15)->withQueryString();
        // Plazos de atención (SLA, D-34 provisional): semáforo por ticket con las versiones de política cargadas una vez.
        $tickets->getCollection()->load(CiclosTicket::RELACIONES);
        $politicas = SlaTicket::politicas();
        $evaluador = app(SlaTicket::class);

        return view('tickets.index', [
            'tickets' => $tickets,
            'porCalificar' => $porCalificar,
            'slas' => $tickets->getCollection()->mapWithKeys(fn (Ticket $t) => [$t->id => $evaluador->evaluar($t, $politicas)]),
            'procesos' => Proceso::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'filtros' => $f, 'tipos' => TipoTicket::cases(), 'prioridades' => Prioridad::cases(),
            'estados' => EstadoTicket::cases(), 'bandeja' => $bandeja, 'verQr' => $verQr,
        ]);
    }

    public function create(Request $request, ContextoDespacho $despacho): View
    {
        Gate::authorize('create', Ticket::class);
        $actor = $request->user();
        $valores = [];
        $origen = null;
        if ($request->query('desde') === 'despacho') {
            $contexto = $despacho->resolver($actor, $request->session()->get(ContextoDespacho::SESION, []));
            $origen = ['valido' => $contexto['proceso'] !== null];
            if ($origen['valido']) {
                $valores = array_filter([
                    'proceso_id' => $contexto['proceso']->id,
                    'subarea_id' => $contexto['subareaEfectiva']?->id,
                    'activo_id' => $contexto['activo']?->id,
                    'descripcion' => $contexto['descripcion'],
                ]);
            }
        }
        // B-13: registrar una incidencia desde una orden precarga su contexto (solo si la cuenta puede consultar la orden).
        // No crea la asociación: la decide el Supervisor del proceso al clasificar y asignar (VincularTicketOrden).
        if ($request->query('desde') === 'orden') {
            $orden = Operacion::query()->find((int) $request->query('operacion'));
            $valida = $orden !== null && $orden->proceso_id !== null && $actor->can('view', $orden);
            $origen = ['valido' => $valida, 'orden' => $valida ? $orden->codigo : null];
            if ($valida) {
                $valores = array_filter(['proceso_id' => $orden->proceso_id, 'subarea_id' => $orden->subarea_id, 'activo_id' => $orden->activo_id]);
            }
        }
        // B-19 (D-07 §4.2): reporte nuevo vinculado a un ticket cerrado del mismo solicitante; RegistrarTicket lo revalida.
        if ($request->query('desde') === 'ticket') {
            $anterior = Ticket::query()->find((int) $request->query('anterior'));
            $valida = $anterior !== null && $actor->can('registrarVinculado', $anterior);
            $origen = ['valido' => $valida, 'ticket' => $valida ? $anterior->codigo : null, 'ticket_id' => $valida ? $anterior->id : null];
            if ($valida) {
                $valores = array_filter(['proceso_id' => $anterior->proceso_id, 'subarea_id' => $anterior->subarea_id, 'activo_id' => $anterior->activo_id]);
            }
        }

        return view('tickets.crear', [
            'procesos' => Proceso::query()->seleccionablesPara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'subareas' => Subarea::query()->visiblePara($actor)->where('activo', true)
                ->whereHas('proceso', fn ($q) => $q->seleccionablesPara($actor))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'proceso_id']),
            'activos' => Activo::query()->visiblePara($actor)->where('activo', true)
                ->whereHas('proceso', fn ($q) => $q->seleccionablesPara($actor))
                ->where(fn ($q) => $q->whereNull('subarea_id')->orWhereHas('subarea', fn ($s) => $s->where('activo', true)))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'proceso_id', 'subarea_id']),
            'tipos' => TipoTicket::cases(), 'token' => (string) Str::uuid(), 'valores' => $valores, 'origen' => $origen,
        ]);
    }

    public function store(RegistrarTicketSolicitud $request, RegistrarTicket $registrar): RedirectResponse
    {
        $ticket = $registrar->ejecutar($request->user(), $request->validated());

        return redirect()->route('tickets.show', $ticket)->with('status', $ticket->wasRecentlyCreated
            ? 'Ticket registrado. Espera clasificación antes de asignarlo.' : 'Este formulario ya registró el ticket; no se creó un duplicado.');
    }

    public function show(Request $request, Ticket $ticket, OpcionesCorrectivo $opcionesCorrectivo,
        VigenciaResolucionTicket $vigencia, IndicadoresTicket $indicadores, CiclosTicket $ciclos): View
    {
        Gate::authorize('view', $ticket);
        $ticket->load(['proceso', 'subarea', 'activo', 'creadoPor', 'responsable', 'clasificadoPor',
            'asignaciones.responsable', 'asignaciones.anterior', 'asignaciones.asignadoPor',
            'seguimientos.autor', 'seguimientos.evidencia', 'ordenCorrectiva.operacion',
            'resoluciones.autor', 'resoluciones.evidencias', 'resoluciones.verificacion.verificador', 'resoluciones.verificacion.recepcion',
            'resoluciones.verificaciones.verificador', 'resoluciones.verificaciones.rectificaciones',
            'rectificaciones.solicitante', 'rectificaciones.decisor', 'rectificaciones.evidencia',
            // B-27: ciclos de resolución y primera verificación válida sin consultas adicionales por ciclo.
            'verificaciones.rectificaciones', 'reaperturas']);
        $actor = $request->user();
        $vinculoOrdenVigente = $ticket->ordenVigente()->with(['operacion', 'vinculadoPor:id,name'])->first();
        $puedeDerivar = $ticket->ordenCorrectiva === null && ! $ticket->proyectoVigente()->exists() && $vinculoOrdenVigente === null
            && $ticket->tipo === TipoTicket::Falla
            && in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true)
            && $actor->can('derivarCorrectivo', $ticket);
        $supervisoresDerivacion = $puedeDerivar ? $opcionesCorrectivo->para($actor)['supervisores']
            ->filter(fn ($persona) => in_array((string) $ticket->proceso_id, explode(',', $persona->procesos), true))->values() : collect();
        $candidatos = $actor->can('assign', $ticket) ? User::query()->where('activo', true)->where('rol', Rol::Operador->value)
            ->where('area_id', $ticket->proceso->area_id)
            ->whereHas('procesos', fn ($q) => $q->where('procesos.id', $ticket->proceso_id)->where('proceso_usuario.activo', true))
            ->orderBy('name')->get(['id', 'name']) : collect();
        $eventos = DB::table('eventos_auditoria as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'ticket')->where('e.entidad_id', $ticket->id)
            ->orderBy('e.id')->get(['e.id', 'e.accion', 'e.valores', 'e.created_at', 'u.name as actor']);
        $seguimientos = $ticket->seguimientos->keyBy('id');
        $linea = $eventos->flatMap(function ($evento) use ($seguimientos) {
            $id = json_decode($evento->valores ?? '{}', true)['seguimiento_id'] ?? null;
            $seguimiento = $id ? $seguimientos->get($id) : null;
            $soloSeguimiento = in_array($evento->accion, ['ticket.atencion_iniciada', 'ticket.seguimiento_registrado',
                'ticket.resolucion_propuesta', 'ticket.verificacion_conforme', 'ticket.verificacion_devuelta', 'ticket.reabierto',
                'ticket.cierre_sin_intervencion_propuesto', 'ticket.reapertura_solicitada',
                'ticket.rectificacion_solicitada', 'ticket.rectificacion_autorizada', 'ticket.rectificacion_rechazada'], true);

            return collect([
                ...($soloSeguimiento ? [] : [(object) ['evento' => $evento, 'seguimiento' => null]]),
                ...($seguimiento ? [(object) ['evento' => null, 'seguimiento' => $seguimiento]] : []),
            ]);
        })->values();

        $ultimaResolucion = $ticket->resoluciones->sortByDesc('numero')->first();
        // La vista solo ofrece el formulario; DecidirVerificacionTicket repite cada comprobación con el ticket bloqueado.
        $ultimaVerificacion = $ultimaResolucion?->verificacion;
        $pendiente = $ticket->estado === EstadoTicket::PendienteVerificacion && $ultimaResolucion !== null
            && ($ultimaVerificacion === null || $ultimaVerificacion->rectificada());
        $impedimento = $pendiente && $actor->can('verificarResolucion', $ticket)
            ? $vigencia->impedimentoVerificacion($actor, $ticket, $ultimaResolucion) : null;
        $puedeVerificar = $pendiente && $actor->can('verificarResolucion', $ticket) && $impedimento === null;
        $rectificaciones = $ticket->rectificaciones->sortByDesc('id');
        $rectificacionPendiente = $rectificaciones->first(fn ($r) => $r->estado === EstadoRectificacionTicket::Pendiente);
        $sinOrden = $ticket->ordenCorrectiva === null && $ticket->proyectoVigente()->doesntExist()
            && $ticket->ordenVigente()->doesntExist();
        $puedeSolicitarRectificacion = $sinOrden && $ticket->estado === EstadoTicket::Cerrado
            && $ultimaVerificacion?->decision === DecisionVerificacionTicket::Conforme
            && ! $rectificaciones->contains(fn ($r) => (int) $r->verificacion_ticket_id === (int) $ultimaVerificacion->id
                && $r->estado !== EstadoRectificacionTicket::Rechazada)
            && $actor->can('solicitarRectificacion', $ticket);
        $puedeDecidirRectificacion = $sinOrden && $rectificacionPendiente !== null
            && $ticket->estado === EstadoTicket::Cerrado && $actor->can('decidirRectificacion', $ticket)
            // Integración B-19/B-28: una solicitud sobre una verificación que ya no sostiene el cierre no se ofrece.
            && (int) $rectificacionPendiente->verificacion_ticket_id === (int) $ultimaVerificacion?->id
            && (int) $actor->id !== (int) $rectificacionPendiente->solicitada_por_id
            && (int) $actor->id !== (int) $ultimaVerificacion?->verificada_por_id
            && ! $ticket->asignaciones->contains('responsable_id', $actor->id)
            && $vigencia->impedimentoVerificacion($actor, $ticket, $ultimaResolucion) === null;
        $evidenciasCitables = $ticket->estado === EstadoTicket::EnAtencion && $actor->can('proponerResolucion', $ticket)
            ? $ticket->seguimientos->pluck('evidencia')->filter()->sortBy('id')->values() : collect();

        $vinculoProyecto = $ticket->proyectoVigente()->with(['proyecto.operacion', 'vinculadoPor'])->first();
        $vinculoProyectoVisible = $vinculoProyecto && $actor->can('view', $vinculoProyecto->proyecto) ? $vinculoProyecto : null;
        $historialProyectos = $ticket->vinculosProyecto()->with(['proyecto.operacion', 'vinculadoPor', 'retiradoPor'])
            ->orderBy('id')->get()->filter(fn ($v) => $actor->can('view', $v->proyecto));
        $puedeVincularProyecto = $actor->can('assign', $ticket) && $actor->can('create', Proyecto::class)
            && $ticket->ordenCorrectiva === null && $vinculoOrdenVigente === null
            && in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true);
        $busquedaProyecto = $request->query('proyecto_q', '');
        $busquedaProyecto = is_string($busquedaProyecto) ? mb_substr(trim($busquedaProyecto), 0, 100) : '';
        $proyectosCandidatos = $puedeVincularProyecto
            ? Proyecto::query()->visiblePara($actor)->whereHas('operacion', fn ($q) => $q
                ->where('proceso_id', $ticket->proceso_id)->where('subarea_id', $ticket->subarea_id)
                ->where('activo_id', $ticket->activo_id)->whereNotIn('estado', [EstadoOperacion::Cancelada->value,
                    EstadoOperacion::Finalizada->value]))
                ->when($busquedaProyecto !== '', function ($q) use ($busquedaProyecto) {
                    $texto = '%'.addcslashes($busquedaProyecto, '%_\\').'%';
                    $q->where(fn ($b) => $b->where('proyectos.codigo', 'like', $texto)
                        ->orWhereHas('operacion', fn ($o) => $o->where('operaciones.nombre', 'like', $texto)));
                })
                ->with('operacion:id,nombre,area_id,supervisor_id,proceso_id')->orderByDesc('id')->limit(100)->get()
                ->filter(fn ($proyecto) => $actor->can('vincularProyecto', [$ticket, $proyecto])) : collect();

        // B-13: asociación con una orden general o preventiva (relación principal única; ver VincularTicketOrden).
        $puedeVincularOrden = $actor->can('assign', $ticket) && $actor->can('create', Operacion::class)
            && $ticket->ordenCorrectiva === null && ! $ticket->proyectoVigente()->exists()
            && in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true);
        $tipos = app(IncidenciasOrdenGeneral::class);
        $ordenesCandidatas = $puedeVincularOrden
            ? Operacion::query()->visiblePara($actor)->where('proceso_id', $ticket->proceso_id)->where('subarea_id', $ticket->subarea_id)
                ->where('activo_id', $ticket->activo_id)->whereNotIn('estado', [EstadoOperacion::Cancelada->value, EstadoOperacion::Finalizada->value])
                ->whereDoesntHave('ordenCorrectiva')->whereDoesntHave('proyecto')
                ->orderByDesc('id')->limit(100)->get(['id', 'codigo', 'nombre', 'area_id', 'supervisor_id', 'proceso_id', 'subarea_id', 'activo_id', 'estado'])
                ->filter(fn (Operacion $orden) => $actor->can('vincularOrden', [$ticket, $orden]))
                ->map(fn (Operacion $orden) => (object) ['orden' => $orden, 'tipo' => $tipos->tipoOrden($orden)])->values()
            : collect();
        $vinculoOrdenVisible = $vinculoOrdenVigente && $actor->can('view', $vinculoOrdenVigente->operacion) ? $vinculoOrdenVigente : null;
        $historialOrdenes = $ticket->vinculosOrden()->with(['operacion', 'vinculadoPor:id,name', 'retiradoPor:id,name'])
            ->orderBy('id')->get()->filter(fn ($v) => $actor->can('view', $v->operacion))->values();

        return view('tickets.show', ['ticket' => $ticket, 'candidatos' => $candidatos,
            'vinculoOrden' => $vinculoOrdenVisible, 'vinculoOrdenOculto' => $vinculoOrdenVigente !== null && $vinculoOrdenVisible === null,
            'puedeVincularOrden' => $puedeVincularOrden, 'ordenesCandidatas' => $ordenesCandidatas, 'historialOrdenes' => $historialOrdenes,
            'tokenVinculoOrden' => (string) Str::uuid(),
            'continuidadInactivo' => app(ContinuidadTicket::class)->aplica($ticket),
            'linea' => $linea, 'tokenSeguimiento' => (string) Str::uuid(), 'tokenResolucion' => (string) Str::uuid(),
            'puedeDerivar' => $puedeDerivar, 'supervisoresDerivacion' => $supervisoresDerivacion,
            'ultimaResolucion' => $ultimaResolucion, 'puedeVerificar' => $puedeVerificar, 'impedimentoVerificacion' => $impedimento,
            'rectificaciones' => $rectificaciones, 'rectificacionPendiente' => $rectificacionPendiente,
            'puedeSolicitarRectificacion' => $puedeSolicitarRectificacion, 'puedeDecidirRectificacion' => $puedeDecidirRectificacion,
            'tokenRectificacion' => (string) Str::uuid(),
            'evidenciasCitables' => $evidenciasCitables,
            'vigenciaCierre' => $ticket->estado === EstadoTicket::Cerrado ? $vigencia->cierreVigente($ticket) : null,
            'vigenciaTecnica' => ($ticket->ordenCorrectiva || $vinculoProyecto || $vinculoOrdenVigente) ? $vigencia->requisitoTecnico($ticket) : null,
            'tiempos' => $indicadores->calcular($ticket), 'ciclosResolucion' => $ciclos->ciclos($ticket),
            // Plazos de atención (SLA, D-34 provisional).
            'sla' => app(SlaTicket::class)->evaluar($ticket),
            // Compras pedidas desde este trabajo (solo las que la cuenta puede ver).
            'comprasTrabajo' => \App\Models\SolicitudCompra::query()->visiblePara($request->user())
                ->whereIn('id', \Illuminate\Support\Facades\DB::table('origenes_solicitud_compra')->where('ticket_id', $ticket->id)->select('solicitud_compra_id'))
                ->latest('id')->get(['id', 'codigo', 'estado']),
            'vinculoProyecto' => $vinculoProyectoVisible, 'puedeVincularProyecto' => $puedeVincularProyecto,
            'historialProyectos' => $historialProyectos,
            'proyectosCandidatos' => $proyectosCandidatos, 'busquedaProyecto' => $busquedaProyecto,
            'tokenVinculo' => (string) Str::uuid(),
            'tipos' => TipoTicket::cases(), 'prioridades' => Prioridad::cases()]);
    }

    public function clasificar(ClasificarTicketSolicitud $request, Ticket $ticket, ClasificarTicket $clasificar): RedirectResponse
    {
        $clasificar->ejecutar($request->user(), $ticket, $request->validated());

        return redirect()->route('tickets.show', $ticket)->with('status', 'Clasificación registrada.');
    }

    public function asignar(AsignarTicketSolicitud $request, Ticket $ticket, AsignarTicket $asignar): RedirectResponse
    {
        $asignar->ejecutar($request->user(), $ticket, $request->validated());

        return redirect()->route('tickets.show', $ticket)->with('status', 'Responsable asignado.');
    }
}
