<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\ActualizarProyecto;
use App\Actions\Proyectos\CrearProyecto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPlanificacion;
use App\Enums\ModalidadProyecto;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\ActualizarProyectoSolicitud;
use App\Http\Requests\Proyectos\GuardarProyectoSolicitud;
use App\Http\Requests\Proyectos\ListarProyectosSolicitud;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Queries\Despacho\ContextoDespacho;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Queries\Proyectos\OpcionesProyecto;
use App\Queries\Proyectos\PreparacionModalidadProyecto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * M8.1 (UX-36, UX-37): bandeja, alta, ficha y edición de proyectos. La orden central se consulta y gestiona en las
 * pantallas de órdenes de M5 (no hay un segundo ciclo de vida ni un segundo motor de autorizaciones).
 */
class ProyectoController extends Controller
{
    public function index(ListarProyectosSolicitud $request): View
    {
        $f = $request->validated();
        $actor = $request->user();
        $consulta = Proyecto::query()->visiblePara($actor)->with([
            'operacion:id,codigo,nombre,proceso_id,supervisor_id,estado,fecha_inicio,fecha_limite',
            'operacion.proceso:id,codigo,nombre', 'operacion.supervisor:id,name', 'coordinador:id,name',
        ]);
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn (Builder $b) => $b->where('proyectos.codigo', 'like', $q)
                ->orWhereHas('operacion', fn (Builder $o) => $o->where('operaciones.nombre', 'like', $q)));
        }
        if (isset($f['modalidad'])) {
            $consulta->where('proyectos.modalidad', $f['modalidad']);
        }
        if (isset($f['proceso_id'])) {
            $consulta->whereHas('operacion', fn (Builder $o) => $o->where('operaciones.proceso_id', $f['proceso_id']));
        }
        if (isset($f['estado'])) {
            $consulta->whereHas('operacion', fn (Builder $o) => $o->where('operaciones.estado', $f['estado']));
        }

        return view('proyectos.index', [
            'proyectos' => $consulta->orderByDesc('proyectos.id')->paginate(15)->withQueryString(),
            'procesos' => Proceso::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'filtros' => $f, 'modalidades' => ModalidadProyecto::cases(), 'estados' => EstadoOperacion::cases(),
        ]);
    }

    /**
     * Con ?desde=despacho se precarga el contexto de «¿Qué va a trabajar hoy?», releído de la sesión y revalidado; la
     * URL no lleva IDs. Nada se crea hasta confirmar el formulario.
     */
    public function create(Request $request, OpcionesProyecto $opciones, ContextoDespacho $despacho): View
    {
        Gate::authorize('create', Proyecto::class);
        $actor = $request->user();
        $opcionesFormulario = $opciones->para($actor);
        $valores = ['prioridad' => Prioridad::Media->value, 'supervisor_id' => $actor->rolDefinido() === Rol::Supervisor ? $actor->id : null,
            'fecha_inicio' => Operacion::hoy(), 'fecha_limite' => Operacion::hoy()];

        $origen = null;
        if ($request->query('desde') === 'despacho') {
            $contexto = $despacho->resolver($actor, $request->session()->get(ContextoDespacho::SESION, []));
            $proceso = $contexto['proceso'];
            $origen = ['valido' => $proceso !== null && $opcionesFormulario['procesos']->contains('id', $proceso->id)];
            if ($origen['valido']) {
                $valores += array_filter(['proceso_id' => $proceso->id, 'subarea_id' => $contexto['subareaEfectiva']?->id,
                    'activo_id' => $contexto['activo']?->id]);
            }
        }

        return view('proyectos.crear', [
            ...$opcionesFormulario,
            'valores' => $valores,
            'prioridades' => Prioridad::cases(),
            'modalidades' => ModalidadProyecto::cases(),
            'origen' => $origen,
            'tokenEnvio' => (string) Str::uuid(),
        ]);
    }

    public function store(GuardarProyectoSolicitud $request, CrearProyecto $crear): RedirectResponse
    {
        $proyecto = $crear->ejecutar($request->user(), $request->datos(), $request->token());
        if (! $proyecto->wasRecentlyCreated) {
            return redirect()->route('proyectos.show', $proyecto)
                ->with('status', "El proyecto {$proyecto->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
        }

        return redirect()->route('proyectos.show', $proyecto)->with('status',
            "Proyecto {$proyecto->codigo} registrado con su orden central {$proyecto->operacion->codigo} en borrador. Planifícala y solicita la autorización técnica en la orden.");
    }

    public function show(Request $request, Proyecto $proyecto, PreparacionModalidadProyecto $preparacion, ConformidadEntregablesProyecto $conformidad): View
    {
        $proyecto->load(['operacion.proceso:id,codigo,nombre', 'operacion.subarea:id,codigo,nombre', 'operacion.activo:id,codigo,nombre',
            'operacion.area:id,codigo,nombre', 'operacion.supervisor:id,name', 'coordinador:id,name,cargo', 'creadoPor:id,name']);
        Gate::authorize('view', $proyecto);
        $actor = $request->user();
        // M8.3: cronograma vigente con sus ejecutores activos (las retiradas se consultan en la ficha de cada hito).
        $hitos = $proyecto->hitos()->where('estado', EstadoPlanificacion::Planificado->value)->orderBy('orden')->orderBy('secuencia')
            ->with(['entregables' => fn ($q) => $q->where('estado', EstadoPlanificacion::Planificado->value)->orderBy('secuencia'),
                'entregables.actividad.responsable',
                'entregables.asignaciones' => fn ($q) => $q->where('activa', true)->orderBy('id'),
                'entregables.asignaciones.usuario', 'entregables.asignaciones.proveedor', 'entregables.asignaciones.contrato.proveedores'])->get();
        $hitos->each(fn ($h) => $h->entregables->each->setRelation('hito', $h));
        // M8.4: estado de recepción de cada entregable vigente (derivado de su última presentación) y resumen por estado.
        $recepcion = $conformidad->vigentes($proyecto);
        $estadosRecepcion = $recepcion->mapWithKeys(fn ($e) => [$e->id => $conformidad->estado($e)]);
        $conteosRecepcion = $conformidad->resumen($proyecto);

        return view('proyectos.show', [
            'proyecto' => $proyecto,
            'conteosRecepcion' => $conteosRecepcion,
            'estadosRecepcion' => $estadosRecepcion,
            'requisitoEntregables' => $conformidad->requisito($proyecto->operacion),
            'orden' => $proyecto->operacion,
            'preparacion' => $preparacion->requisitos($proyecto),
            'hitos' => $hitos,
            'cubiertos' => $hitos->flatMap->entregables->mapWithKeys(fn ($e) => [$e->id => $preparacion->cubierto($e, $proyecto->operacion)]),
            'planifica' => $actor->can('planificar', $proyecto),
            'contratos' => $actor->can('viewAny', Contrato::class)
                ? $proyecto->contratos()->with('proveedores:id,codigo,razon_social')->orderByDesc('id')->get()
                : null,
            'versiones' => $actor->can('verHistorial', $proyecto)
                ? $proyecto->versiones()->with(['registradaPor:id,name', 'coordinador:id,name'])->orderByDesc('version')->get()
                : null,
        ]);
    }

    public function edit(Request $request, Proyecto $proyecto, OpcionesProyecto $opciones): View
    {
        $proyecto->load(['operacion.proceso:id,codigo,nombre', 'operacion.subarea:id,codigo,nombre', 'operacion.activo:id,codigo,nombre']);
        Gate::authorize('update', $proyecto);
        $procesoId = (string) $proyecto->operacion->proceso_id;
        $coordinadores = $opciones->para($request->user())['coordinadores']
            ->filter(fn ($u) => in_array($procesoId, explode(',', $u->procesos), true))->values();
        // El coordinador vigente se conserva como opción aunque ya no sea apto: dejarlo igual no lo revalida.
        if ($proyecto->coordinador_id !== null && ! $coordinadores->contains('id', $proyecto->coordinador_id)) {
            $actual = $proyecto->coordinador()->first(['id', 'name', 'cargo', 'rol']);
            if ($actual !== null) {
                $coordinadores->prepend((object) ['id' => $actual->id, 'name' => $actual->name, 'cargo' => $actual->cargo,
                    'rol' => ucfirst((string) $actual->rol).' · ya no cumple los requisitos', 'procesos' => $procesoId]);
            }
        }

        return view('proyectos.editar', [
            'proyecto' => $proyecto,
            'orden' => $proyecto->operacion,
            'coordinadores' => $coordinadores,
            'modalidades' => ModalidadProyecto::cases(),
        ]);
    }

    public function update(ActualizarProyectoSolicitud $request, Proyecto $proyecto, ActualizarProyecto $actualizar): RedirectResponse
    {
        $anterior = $proyecto->version;
        $proyecto = $actualizar->ejecutar($request->user(), $proyecto, $request->datos());

        return redirect()->route('proyectos.show', $proyecto)->with('status', $proyecto->version === $anterior
            ? 'No había cambios que guardar; la versión vigente se conserva.'
            : "Proyecto {$proyecto->codigo} actualizado: versión {$proyecto->version}.");
    }
}
