<?php

namespace App\Queries\Finanzas;

use App\Enums\EstadoReasignacion;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\ProyectoInfraestructura;
use App\Models\ReasignacionPresupuesto;

/**
 * Estado de cuenta de una infraestructura en un ejercicio, en centavos: asignado, reasignaciones ejecutadas (entradas
 * menos salidas), comprometido pendiente y ejecutado por los mantenimientos de sus activos, y disponible.
 */
class EstadoCuentaInfraestructura
{
    /** @return array{asignado: int, reasignado: int, comprometido: int, ejecutado: int, disponible: int} */
    public function calcular(PresupuestoAnual $presupuesto, int $infraestructuraId): array
    {
        $asignado = PresupuestoAnual::centavos(AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)
            ->where('infraestructura_id', $infraestructuraId)->value('monto') ?? 0);
        $ejecutadas = ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)->where('estado', EstadoReasignacion::Ejecutada->value);
        $reasignado = (clone $ejecutadas)->where('destino_infraestructura_id', $infraestructuraId)->get()->sum(fn ($r) => PresupuestoAnual::centavos($r->monto_aprobado))
            - (clone $ejecutadas)->where('origen_infraestructura_id', $infraestructuraId)->get()->sum(fn ($r) => PresupuestoAnual::centavos($r->monto_aprobado));
        $movimientos = MovimientoPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
            ->whereHas('mantenimiento.activo', fn ($a) => $a->where('infraestructura_id', $infraestructuraId))->get();
        $ejecutado = $movimientos->where('tipo', TipoMovimientoPresupuesto::Gasto)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
        $liquidado = $movimientos->whereNotNull('compromiso_origen_id')->groupBy('compromiso_origen_id')
            ->map(fn ($g) => $g->sum(fn ($m) => PresupuestoAnual::centavos($m->monto)));
        $comprometido = $movimientos->where('tipo', TipoMovimientoPresupuesto::Compromiso)
            ->sum(fn ($c) => max(0, PresupuestoAnual::centavos($c->monto) - (int) ($liquidado[$c->id] ?? 0)));

        // Etapa 7: el presupuesto de los proyectos abiertos dentro de la infraestructura queda comprometido.
        $comprometido += ProyectoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->where('infraestructura_id', $infraestructuraId)
            ->where('alcance', ProyectoInfraestructura::EXISTENTE)->whereNotIn('estado', ['cerrado', 'cancelado'])->get()
            ->sum(fn ($p) => PresupuestoAnual::centavos($p->presupuesto_monto ?? 0));

        return ['asignado' => $asignado, 'reasignado' => $reasignado, 'comprometido' => $comprometido, 'ejecutado' => $ejecutado,
            'disponible' => $asignado + $reasignado - $comprometido - $ejecutado];
    }

    /** Presupuesto institucional sin distribuir (centavos). */
    public function sinDistribuir(PresupuestoAnual $presupuesto): int
    {
        return PresupuestoAnual::centavos($presupuesto->monto_total) - AsignacionPresupuestoInfraestructura::query()
            ->where('presupuesto_anual_id', $presupuesto->id)->get()->sum(fn ($a) => PresupuestoAnual::centavos($a->monto))
            // Etapa 7: el presupuesto de los proyectos de infraestructura nueva abiertos sale del institucional.
            - ProyectoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->where('alcance', ProyectoInfraestructura::NUEVA)
                ->whereNotIn('estado', ['cerrado', 'cancelado'])->get()->sum(fn ($p) => PresupuestoAnual::centavos($p->presupuesto_monto ?? 0));
    }
}
