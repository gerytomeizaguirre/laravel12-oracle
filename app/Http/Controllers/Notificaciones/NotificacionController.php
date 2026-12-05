<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\AlertaCondicion;
use App\Models\ConteoInventario;
use App\Models\LecturaMedidor;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Operacion;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proyecto;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Models\TrasladoMaterial;
use App\Notifications\AvisoInterno;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * M11.2: centro de notificaciones internas. Cada consulta parte de las notificaciones de la cuenta en sesión, de modo
 * que un identificador ajeno responde 404. Marcar como leída solo cambia read_at (idempotente) y nunca altera estados
 * de negocio. Abrir reautoriza la entidad con su Policy view antes de redirigir. Las vistas GET no escriben nada.
 */
class NotificacionController extends Controller
{
    /** Entidades enlazables: modelo y ruta interna de su ficha. */
    public const ENTIDADES = [
        'actividad' => [Actividad::class, 'actividades.show'],
        'ticket' => [Ticket::class, 'tickets.show'],
        'operacion' => [Operacion::class, 'operaciones.show'],
        // Fase 4: lecturas pendientes de revisión y alertas de condición.
        'lectura_medidor' => [LecturaMedidor::class, 'lecturas.show'],
        'alerta_condicion' => [AlertaCondicion::class, 'alertas-condicion.show'],
        // Avisos de tareas: se abre su mantenimiento o la obra del proyecto.
        'mantenimiento' => [Mantenimiento::class, 'mantenimientos.show'],
        'proyecto' => [Proyecto::class, 'obra-proyecto.show'],
        'presupuesto_anual' => [PresupuestoAnual::class, 'presupuestos-anuales.show'],
        'material' => [Material::class, 'materiales.show'],
        'solicitud_compra' => [SolicitudCompra::class, 'solicitudes-compra.show'],
        'orden_compra' => [OrdenCompra::class, 'ordenes-compra.show'],
        'traslado_material' => [TrasladoMaterial::class, 'traslados-material.show'],
        'conteo_inventario' => [ConteoInventario::class, 'conteos-inventario.show'],
    ];

    public function index(Request $request): View
    {
        $actor = $request->user();
        $datos = $request->validate([
            'estado' => ['nullable', Rule::in(['todas', 'no_leidas'])],
            'tipo' => ['nullable', Rule::in(array_keys(AvisoInterno::TIPOS))],
        ]);
        $estado = $datos['estado'] ?? 'todas';
        $tipo = $datos['tipo'] ?? null;

        $notificaciones = $actor->notifications()
            ->when($estado === 'no_leidas', fn ($q) => $q->whereNull('read_at'))
            ->when($tipo, fn ($q, string $t) => $q->where('type', $t))
            ->latest()->orderByDesc('id')->paginate(20)->withQueryString();

        // Recordatorios calculados al consultar (sin guardar ni programar nada): actividades propias abiertas.
        $recordatorios = null;
        if ($actor->can('viewAny', Actividad::class)) {
            $propias = Actividad::query()->visiblePara($actor)->where('responsable_id', $actor->id)->noTerminales();
            $hoy = Operacion::hoy();
            $recordatorios = [
                'atrasadas' => (clone $propias)->where('fecha_limite', '<', $hoy)->count(),
                'proximas' => (clone $propias)->whereBetween('fecha_limite', [$hoy, now(Operacion::ZONA)->addDays(7)->toDateString()])->count(),
            ];
        }

        return view('notificaciones.index', [
            'notificaciones' => $notificaciones,
            'estado' => $estado,
            'tipo' => $tipo,
            'total' => $actor->notifications()->count(),
            'noLeidas' => $actor->unreadNotifications()->count(),
            'recordatorios' => $recordatorios,
        ]);
    }

    public function leer(Request $request, string $notificacion): RedirectResponse
    {
        $this->propia($request, $notificacion)->markAsRead();

        return back()->with('status', 'Notificación marcada como leída.');
    }

    public function leerSeleccionadas(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['uuid'],
        ], ['ids.required' => 'Selecciona al menos una notificación.', 'ids.*' => 'La selección no es válida.']);

        // Solo las propias: los identificadores ajenos se ignoran sin revelar si existen.
        $marcadas = $request->user()->unreadNotifications()->whereIn('id', $datos['ids'])->update(['read_at' => now()]);

        return back()->with('status', $marcadas === 1 ? 'Se marcó 1 notificación como leída.' : "Se marcaron {$marcadas} notificaciones como leídas.");
    }

    public function abrir(Request $request, string $notificacion): RedirectResponse
    {
        $aviso = $this->propia($request, $notificacion);
        $aviso->markAsRead();
        [$modelo, $ruta] = self::ENTIDADES[$aviso->data['entidad_tipo'] ?? ''] ?? [null, null];
        $entidad = $modelo ? $modelo::query()->find((int) ($aviso->data['entidad_id'] ?? 0)) : null;

        if (! $entidad || ! Gate::forUser($request->user())->allows('view', $entidad)) {
            return redirect()->route('notificaciones.index')
                ->with('status', 'El elemento de esta notificación ya no está disponible para tu cuenta.');
        }

        return redirect()->route($ruta, $entidad);
    }

    private function propia(Request $request, string $id): DatabaseNotification
    {
        return $request->user()->notifications()->whereKey($id)->firstOrFail();
    }
}
