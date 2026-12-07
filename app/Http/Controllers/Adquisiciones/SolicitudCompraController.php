<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionCompras;
use App\Enums\EstadoSolicitudCompra;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Policies\SolicitudCompraPolicy;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Adquisiciones (etapa 1): solicitudes de compra. Consultas desde SolicitudCompra::visiblePara; actos en GestionCompras. */
class SolicitudCompraController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SolicitudCompra::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::in(EstadoSolicitudCompra::valores())],
            'q' => ['nullable', 'string', 'max:50'],
        ]);
        $solicitudes = SolicitudCompra::query()->visiblePara($actor)
            ->with(['infraestructura:id,codigo,nombre', 'solicitante:id,name'])->withCount('lineas')
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->when($filtros['q'] ?? null, fn (Builder $q, string $t) => $q->where('codigo', 'like', '%'.addcslashes(mb_strtoupper($t), '%_\\').'%'))
            ->latest('id')->paginate(20)->withQueryString();

        return view('solicitudes-compra.index', [
            'solicitudes' => $solicitudes,
            'filtros' => $filtros,
            'porAprobar' => SolicitudCompra::query()->visiblePara($actor)->where('estado', EstadoSolicitudCompra::Enviada)
                ->where('solicitante_id', '!=', $actor->id)->get()->filter(fn ($s) => $actor->can('decidir', $s))->count(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', SolicitudCompra::class);

        // Versión reducida: la compra se pide desde un trabajo (ticket o mantenimiento), que fija la infraestructura.
        $origen = $this->origenSolicitado($request);
        if ($origen === null) {
            // Sin origen: se elige el mantenimiento o ticket abierto (o, el Supervisor, la reposición de una de sus infraestructuras).
            $esSupervisor = $request->user()->rolDefinido() === Rol::Supervisor;
            $deTrabajo = $esSupervisor ? app(AlcanceInfraestructura::class)->gestionadas($request->user()) : app(AlcanceInfraestructura::class)->deTrabajo($request->user());

            return view('solicitudes-compra.elegir-origen', [
                'mantenimientos' => Mantenimiento::query()->visiblePara($request->user())
                    ->whereHas('activo', fn ($a) => $a->whereIn('infraestructura_id', $deTrabajo))
                    ->whereNotIn('estado', ['finalizado', 'cancelado'])->with('activo:id,codigo,nombre')
                    ->orderBy('fecha_programada')->limit(50)->get(['id', 'codigo', 'nombre', 'estado', 'fecha_programada', 'activo_id']),
                'tickets' => Ticket::query()->visiblePara($request->user())->whereIn('infraestructura_id', $deTrabajo)
                    ->whereNotIn('estado', ['resuelto', 'cerrado', 'descartado'])->orderByDesc('id')->limit(50)->get(['id', 'codigo', 'titulo', 'estado']),
                'reposiciones' => $esSupervisor ? InfraestructuraCritica::query()->whereKey($deTrabajo)->orderBy('codigo')->get(['id', 'codigo', 'nombre']) : collect(),
            ]);
        }
        $solicitud = (new SolicitudCompra)->forceFill(['infraestructura_id' => $origen['infraestructura_id'], 'justificacion' => $origen['justificacion']]);

        return view('solicitudes-compra.formulario', $this->datosFormulario($solicitud) + ['origen' => $origen]);
    }

    /** @return array{tipo: string, id: int, etiqueta: string, infraestructura_id: int, justificacion: string}|null */
    private function origenSolicitado(Request $request): ?array
    {
        $alcance = app(AlcanceInfraestructura::class);
        $esSupervisor = $request->user()->rolDefinido() === Rol::Supervisor;
        $reposicion = filter_var($request->query('reposicion'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($esSupervisor && $reposicion && in_array($reposicion, $alcance->gestionadas($request->user()), true)) {
            $infra = InfraestructuraCritica::query()->findOrFail($reposicion);

            return ['tipo' => 'reposicion', 'id' => $infra->id, 'etiqueta' => 'Reposición de inventario · '.$infra->codigo.' · '.$infra->nombre,
                'infraestructura_id' => $infra->id, 'justificacion' => 'Reposición de inventario de '.$infra->codigo.'.'];
        }
        $id = filter_var($request->query('ticket') ?? $request->query('mantenimiento'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id) {
            return null;
        }
        $deTrabajo = $esSupervisor ? $alcance->gestionadas($request->user()) : $alcance->deTrabajo($request->user());
        if ($request->query('ticket')) {
            $ticket = Ticket::query()->find($id);

            return $ticket && $request->user()->can('view', $ticket) && in_array((int) $ticket->infraestructura_id, $deTrabajo, true)
                ? ['tipo' => 'ticket', 'id' => $ticket->id, 'etiqueta' => 'Ticket '.$ticket->codigo.' · '.$ticket->titulo,
                    'infraestructura_id' => (int) $ticket->infraestructura_id, 'justificacion' => 'Para atender el ticket '.$ticket->codigo.': '.$ticket->titulo.'.'] : null;
        }
        $mantenimiento = Mantenimiento::query()->with('activo:id,infraestructura_id,codigo')->find($id);

        return $mantenimiento && $request->user()->can('view', $mantenimiento) && $mantenimiento->activo
            && in_array((int) $mantenimiento->activo->infraestructura_id, $deTrabajo, true) ? ['tipo' => 'mantenimiento', 'id' => $mantenimiento->id,
                'etiqueta' => 'Mantenimiento '.$mantenimiento->codigo.' · '.$mantenimiento->nombre, 'infraestructura_id' => (int) $mantenimiento->activo->infraestructura_id,
                'justificacion' => 'Para el mantenimiento '.$mantenimiento->codigo.' ('.$mantenimiento->activo->codigo.'): '.$mantenimiento->nombre.'.'] : null;
    }

    public function store(Request $request, GestionCompras $compras): RedirectResponse
    {
        $solicitud = $compras->solicitar($request->user(), $request->only(['justificacion', 'lineas', 'token_envio', 'origen_tipo', 'origen_id']));

        // La que crea el Supervisor de la infraestructura queda aprobada de una vez (ajuste del asesor).
        $mensaje = $solicitud->estado === EstadoSolicitudCompra::Aprobada
            ? "Solicitud {$solicitud->codigo} registrada y aprobada. Ya puedes emitir la orden de compra."
            : "Solicitud {$solicitud->codigo} enviada al Supervisor para su aprobación.";

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', $mensaje);
    }

    public function show(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('view', $solicitud);
        $solicitud->load(['infraestructura:id,codigo,nombre', 'solicitante:id,name', 'decididaPor:id,name',
            'lineas.material:id,codigo,nombre,existencia,unidad', 'ordenes.proveedor:id,codigo,razon_social', 'cotizaciones.proveedor:id,codigo,razon_social',
            'cotizaciones.lineas', 'cotizaciones.registradaPor:id,name']);
        $puedeCotizar = $request->user()->can('cotizar', $solicitud);

        return view('solicitudes-compra.show', [
            'solicitud' => $solicitud,
            'verCostos' => SolicitudCompraPolicy::veCostos($request->user(), (int) $solicitud->infraestructura_id),
            'origen' => DB::table('origenes_solicitud_compra')->where('solicitud_compra_id', $solicitud->id)->first(['ticket_id', 'mantenimiento_id']),
            'proveedores' => $puedeCotizar ? Proveedor::query()->proveedores()->where('activo', true)->orderBy('razon_social')->get() : collect(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function edit(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('modificar', $solicitud);
        $solicitud->load('lineas');

        return view('solicitudes-compra.formulario', $this->datosFormulario($solicitud));
    }

    public function update(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        $compras->corregir($request->user(), $solicitud, $request->only(['justificacion', 'lineas', 'version']));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', 'Solicitud corregida y enviada de nuevo para aprobación.');
    }

    public function decidir(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize('decidir', $solicitud);
        $solicitud = $compras->decidir($request->user(), $solicitud, (string) $request->input('decision'), $request->input('motivo_decision'));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', "Solicitud {$solicitud->estado->etiqueta()}.");
    }

    public function cancelar(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize('modificar', $solicitud);
        $compras->cancelar($request->user(), $solicitud, $request->input('motivo'));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', 'Solicitud cancelada.');
    }

    /** @return array<string, mixed> */
    private function datosFormulario(SolicitudCompra $solicitud): array
    {
        $materiales = Material::query()->where('activo', true)->where('infraestructura_id', $solicitud->infraestructura_id)
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia']);

        return ['solicitud' => $solicitud->loadMissing('infraestructura:id,codigo,nombre'), 'materiales' => $materiales, 'token' => (string) Str::uuid()];
    }
}
