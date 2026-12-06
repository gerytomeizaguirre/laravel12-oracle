<?php

namespace App\Queries\Dashboard;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTicket;
use App\Models\AvisoRiesgo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;

/**
 * Panel (versión reducida): estado de cada infraestructura del alcance. Mantenimientos abiertos y atrasados, tickets
 * sin resolver, riesgos predictivos abiertos y, con permiso de finanzas, el saldo disponible del ejercicio abierto.
 */
class EstadoInfraestructuras
{
    public function __construct(private EstadoCuentaInfraestructura $cuentas) {}

    /** @return list<array<string, mixed>> */
    public function consultar(User $actor): array
    {
        if (! $actor->can('viewAny', InfraestructuraCritica::class)) {
            return [];
        }
        $hoy = Operacion::hoy();
        $presupuesto = $actor->can('finanzas.ver') ? PresupuestoAnual::query()->where('estado', 'abierto')->orderByDesc('anio')->first() : null;
        $abiertos = [EstadoMantenimiento::Programado->value, EstadoMantenimiento::Aprobado->value, EstadoMantenimiento::EnEjecucion->value, EstadoMantenimiento::EnRevision->value];

        return InfraestructuraCritica::query()->visiblePara($actor)->where('estado', '!=', 'dada_de_baja')->orderBy('codigo')->limit(30)
            ->get(['id', 'codigo', 'nombre', 'estado'])->map(function (InfraestructuraCritica $i) use ($actor, $hoy, $presupuesto, $abiertos) {
                $mantenimientos = Mantenimiento::query()->visiblePara($actor)->whereIn('estado', $abiertos)
                    ->whereHas('activo', fn ($a) => $a->where('infraestructura_id', $i->id));

                return [
                    'infraestructura' => $i,
                    'mantenimientos' => (clone $mantenimientos)->count(),
                    'atrasados' => (clone $mantenimientos)->whereDate('fecha_programada', '<', $hoy)->count(),
                    'tickets' => Ticket::query()->visiblePara($actor)->where('infraestructura_id', $i->id)
                        ->whereNotIn('estado', [EstadoTicket::Resuelto->value, EstadoTicket::Descartado->value])->count(),
                    'riesgos' => AvisoRiesgo::query()->where('estado', AvisoRiesgo::ABIERTO)->whereHas('activo', fn ($a) => $a->where('infraestructura_id', $i->id))->count(),
                    'disponible' => $presupuesto ? $this->cuentas->calcular($presupuesto, $i->id)['disponible'] : null,
                    'moneda' => $presupuesto?->moneda,
                ];
            })->all();
    }
}
