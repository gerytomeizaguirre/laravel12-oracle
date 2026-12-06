<?php

namespace App\Queries\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoReportePublico;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\PresupuestoAnual;
use App\Models\ReportePublico;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Policies\PresupuestoAnualPolicy;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;

/** Contadores del panel de control para la orientación de infraestructura y mantenimiento (mismo alcance de consulta). */
class ResumenInfraestructura
{
    /** @return array<string, mixed> */
    public function consultar(User $actor): array
    {
        $hoy = now(Zona::ZONA)->toDateString();
        $mantenimientos = Mantenimiento::query()->visiblePara($actor);
        $datos = [
            'infraestructuras' => $actor->can('viewAny', InfraestructuraCritica::class) ? InfraestructuraCritica::query()->visiblePara($actor)->count() : null,
            'activos' => $actor->can('viewAny', Activo::class) ? Activo::query()->visiblePara($actor)->where('activo', true)->count() : null,
            'mant_pendientes' => (clone $mantenimientos)->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::Aprobado->value, EstadoMantenimiento::EnEjecucion->value, EstadoMantenimiento::EnRevision->value])->count(),
            'mant_finalizados' => (clone $mantenimientos)->where('estado', EstadoMantenimiento::Finalizado->value)->count(),
            'tickets_pendientes' => $actor->can('viewAny', ReportePublico::class)
                ? ReportePublico::query()->visiblePara($actor)->whereIn('estado', [EstadoReportePublico::Recibido->value, EstadoReportePublico::Aceptado->value])->count() : null,
            'tareas_atrasadas' => TareaTrabajo::query()->visiblePara($actor)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->whereDate('fecha_prevista', '<', $hoy)->count(),
            'presupuesto' => null,
        ];
        if ($actor->can('viewAny', PresupuestoAnual::class)) {
            $presupuesto = PresupuestoAnual::query()->with(['asignaciones', 'moneda'])->where('anio', now(Zona::ZONA)->year)->first();
            if ($presupuesto) {
                $visibles = PresupuestoAnualPolicy::infraestructurasVisibles($actor);
                $asignado = $consumido = 0;
                foreach ($presupuesto->asignaciones as $a) {
                    if ($visibles !== null && ! in_array((int) $a->infraestructura_id, $visibles, true)) {
                        continue;
                    }
                    $b = app(EstadoCuentaInfraestructura::class)->calcular($presupuesto, (int) $a->infraestructura_id);
                    $asignado += $b['asignado'] + $b['reasignado'];
                    $consumido += $b['comprometido'] + $b['ejecutado'];
                }
                $datos['presupuesto'] = ['anio' => $presupuesto->anio, 'asignado' => $asignado, 'consumido' => $consumido, 'moneda' => $presupuesto->moneda,
                    'porcentaje' => $asignado > 0 ? round($consumido * 100 / $asignado, 1) : 0.0, 'id' => $presupuesto->id];
            }
        }

        return $datos;
    }
}
