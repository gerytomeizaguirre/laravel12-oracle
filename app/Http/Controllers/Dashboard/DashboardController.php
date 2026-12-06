<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\ReportePublico;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Queries\Dashboard\EstadoInfraestructuras;
use App\Queries\Mantenimientos\GraficosPanel;
use App\Queries\Mantenimientos\ResumenInfraestructura;
use App\Queries\Tickets\BandejaTickets;
use Illuminate\Http\Request;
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
                'proyectoInfraestructura:id,codigo,nombre'])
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
}
