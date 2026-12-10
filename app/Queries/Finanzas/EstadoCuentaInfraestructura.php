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
 * Estado de cuenta de una infraestructura en un ejercicio, en centavos: asignado por el Administrador,
 * reasignaciones ejecutadas (entradas menos salidas), compromisos pendientes y gastos de sus mantenimientos (manuales y
 * de las empresas externas al completar su tarea), compras y proyectos cerrados,
 * ingresos reales y disponible. Un gasto o una liberación que cierra un compromiso lo sustituye: no se descuenta dos
 * veces.
 */
class EstadoCuentaInfraestructura
{
    /** @return array{asignado: int, reasignado: int, comprometido: int, ejecutado: int, ingresos: int, disponible: int} */
    public function calcular(PresupuestoAnual $presupuesto, int $infraestructuraId): array
    {
        $asignado = PresupuestoAnual::centavos(AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)
            ->where('infraestructura_id', $infraestructuraId)->value('monto') ?? 0);
        $ejecutadas = ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)->where('estado', EstadoReasignacion::Ejecutada->value);
        $reasignado = (clone $ejecutadas)->where('destino_infraestructura_id', $infraestructuraId)->get()->sum(fn ($r) => PresupuestoAnual::centavos($r->monto_aprobado))
            - (clone $ejecutadas)->where('origen_infraestructura_id', $infraestructuraId)->get()->sum(fn ($r) => PresupuestoAnual::centavos($r->monto_aprobado));
        $movimientos = MovimientoPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
            ->where('infraestructura_id', $infraestructuraId)->get();
        $suma = fn (TipoMovimientoPresupuesto $tipo) => (int) $movimientos->where('tipo', $tipo)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
        $liquidado = $movimientos->whereIn('tipo', [TipoMovimientoPresupuesto::Gasto, TipoMovimientoPresupuesto::Liberacion])
            ->whereNotNull('compromiso_origen_id')->groupBy('compromiso_origen_id')
            ->map(fn ($g) => $g->sum(fn ($m) => PresupuestoAnual::centavos($m->monto)));
        $comprometido = (int) $movimientos->where('tipo', TipoMovimientoPresupuesto::Compromiso)
            ->sum(fn ($c) => max(0, PresupuestoAnual::centavos($c->monto) - (int) ($liquidado[$c->id] ?? 0)));
        // Etapa 7: el presupuesto de los proyectos abiertos dentro de la infraestructura queda comprometido.
        $comprometido += ProyectoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->where('infraestructura_id', $infraestructuraId)
            ->where('alcance', ProyectoInfraestructura::EXISTENTE)->whereNotIn('estado', ['cerrado', 'cancelado'])->get()
            ->sum(fn ($p) => PresupuestoAnual::centavos($p->presupuesto_monto ?? 0));
        // Un proyecto cerrado o cancelado consume lo que costó (presupuesto - saldo devuelto); el saldo vuelve a estar disponible.
        $ejecutado = $suma(TipoMovimientoPresupuesto::Gasto) + self::consumidoPorProyectos(ProyectoInfraestructura::query()
            ->where('presupuesto_anual_id', $presupuesto->id)->where('infraestructura_id', $infraestructuraId)->where('alcance', ProyectoInfraestructura::EXISTENTE));
        $ingresos = $suma(TipoMovimientoPresupuesto::Ingreso);

        return ['asignado' => $asignado, 'reasignado' => $reasignado, 'comprometido' => $comprometido, 'ejecutado' => $ejecutado,
            'ingresos' => $ingresos, 'disponible' => $asignado + $reasignado + $ingresos - $comprometido - $ejecutado];
    }

    /**
     * ¿La infraestructura tiene presupuesto en este ejercicio? Por asignación del Administrador o por una reasignación
     * ejecutada a su favor (antes solo contaba la asignación y una infraestructura financiada por reasignación no podía comprar).
     */
    public function tieneAsignacion(PresupuestoAnual $presupuesto, int $infraestructuraId): bool
    {
        return AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)
            ->where('infraestructura_id', $infraestructuraId)->exists()
            || ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
                ->where('estado', EstadoReasignacion::Ejecutada->value)->where('destino_infraestructura_id', $infraestructuraId)->exists();
    }

    /** Presupuesto institucional sin distribuir (centavos). */
    public function sinDistribuir(PresupuestoAnual $presupuesto): int
    {
        return PresupuestoAnual::centavos($presupuesto->monto_total) - AsignacionPresupuestoInfraestructura::query()
            ->where('presupuesto_anual_id', $presupuesto->id)->get()->sum(fn ($a) => PresupuestoAnual::centavos($a->monto))
            // Etapa 7: el presupuesto de los proyectos de infraestructura nueva abiertos sale del institucional.
            - ProyectoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->where('alcance', ProyectoInfraestructura::NUEVA)
                ->whereNotIn('estado', ['cerrado', 'cancelado'])->get()->sum(fn ($p) => PresupuestoAnual::centavos($p->presupuesto_monto ?? 0))
            // y lo que costaron los ya cerrados o cancelados no vuelve.
            - self::consumidoPorProyectos(ProyectoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->where('alcance', ProyectoInfraestructura::NUEVA));
    }

    /** Presupuesto consumido por los proyectos cerrados o cancelados de la consulta: presupuesto - saldo devuelto (centavos). */
    private static function consumidoPorProyectos($consulta): int
    {
        return (int) $consulta->whereIn('estado', ['cerrado', 'cancelado'])->whereNotNull('presupuesto_monto')->whereNotNull('saldo_devuelto')->get()
            ->sum(fn (ProyectoInfraestructura $p) => max(0, PresupuestoAnual::centavos($p->presupuesto_monto) - PresupuestoAnual::centavos($p->saldo_devuelto)));
    }
}
