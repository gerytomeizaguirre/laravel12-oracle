<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\ReportePublico;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Queries\Dashboard\EstadoInfraestructuras;
use App\Queries\Dashboard\PanelOperativo;
use App\Queries\Mantenimientos\GraficosPanel;
use App\Queries\Mantenimientos\ResumenInfraestructura;
use App\Queries\Tickets\BandejaTickets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /** Elementos que se listan en cada bloque del panel; el listado completo está en su módulo. */
    private const LIMITE_LISTAS = 5;

    /**
     * Fase 1 (J): Panel de control con lo esencial de la orientación infraestructura y mantenimiento: infraestructuras,
     * activos, mantenimientos, tareas, atrasos e incidencias relevantes. Todo con el mismo alcance que sus listados
     * (visiblePara y Policies); no muestra tareas ni tickets ajenos para llenar la pantalla.
     */
    public function index(Request $request, ResumenInfraestructura $resumen, BandejaTickets $bandeja, GraficosPanel $graficos): View
    {
        $actor = $request->user();
        $hoy = now(Operacion::ZONA)->toDateString();
        $verTickets = $actor->can('viewAny', Ticket::class);
        $verQr = $actor->can('viewAny', ReportePublico::class);
        $abiertos = [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value];

        $tareasAtrasadas = TareaTrabajo::query()->visiblePara($actor)
            ->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->whereDate('fecha_prevista', '<', $hoy)
            ->with(['responsable:id,name', 'mantenimiento:id,codigo,nombre,activo_id,estado', 'mantenimiento.activo:id,codigo,nombre',
                'proyecto:id,codigo,operacion_id', 'proyecto.operacion:id,nombre'])
            ->orderBy('fecha_prevista')->orderBy('id')->limit(self::LIMITE_LISTAS)->get();
        $mantenimientosAtrasados = Mantenimiento::query()->visiblePara($actor)
            ->whereIn('estado', $abiertos)->whereDate('fecha_programada', '<', $hoy)
            ->with(['activo:id,codigo,nombre', 'responsable:id,name'])
            ->orderBy('fecha_programada')->orderBy('id')->limit(self::LIMITE_LISTAS)->get();

        return view('dashboard.index', [
            // Versión reducida: estado de cada infraestructura (atrasos, tickets, riesgos y saldo con permiso).
            'estadoInfraestructuras' => app(EstadoInfraestructuras::class)->consultar($actor),
            'resumen' => $resumen->consultar($actor) + [
                'mant_atrasados' => Mantenimiento::query()->visiblePara($actor)->whereIn('estado', $abiertos)->whereDate('fecha_programada', '<', $hoy)->count(),
            ],
            'tareasAtrasadas' => $tareasAtrasadas,
            'mantenimientosAtrasados' => $mantenimientosAtrasados,
            'incidencias' => $verTickets || $verQr ? $bandeja->paginar($actor, 'pendientes', null, $verTickets, $verQr, self::LIMITE_LISTAS) : null,
            'verTickets' => $verTickets,
            'graficos' => $graficos->consultar($actor),
            'corte' => now(),
        ]);
    }

    /**
     * Indicadores detallados (M11.1 anterior: órdenes, actividades, proyectos, planes, recursos y situación financiera).
     * Fase 1 (J): salen del Panel de control, pero se conservan íntegros (consulta, filtros, alcance y privacidad
     * económica) en esta página secundaria, enlazada desde el panel.
     */
    public function indicadores(Request $request, PanelOperativo $panel): View
    {
        $actor = $request->user();
        $datos = $request->validate([
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
        ]);
        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso)
            || ($area && $proceso && $proceso->area_id !== $area->id)) {
            throw ValidationException::withMessages(['filtros' => 'El área o proceso no está disponible para tu cuenta.']);
        }

        return view('dashboard.indicadores', [
            'indicadores' => $panel->consultar($actor, $area?->id, $proceso?->id),
            'areas' => Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->visiblePara($actor)->when($area, fn ($q) => $q->where('area_id', $area->id))
                ->orderBy('nombre')->get(['id', 'area_id', 'nombre']),
            'area' => $area,
            'proceso' => $proceso,
            'corte' => now(),
        ]);
    }
}
