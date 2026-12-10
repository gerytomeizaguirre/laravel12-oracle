<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoTareaTrabajo;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El monto de una tarea de mantenimiento hecha por una empresa externa es dinero que sale: al completarse la tarea se
 * registra como gasto en el presupuesto de la infraestructura (año de la fecha en que se completó). Si después cambia
 * el monto, se registra la diferencia (los movimientos no se modifican). Las tareas de proyectos no pasan por aquí: el
 * proyecto consume su presupuesto al cerrarse. Sin presupuesto abierto y asignado a la infraestructura ese año, no se
 * registra nada (no se bloquea el trabajo).
 */
class GastoContratacionMantenimiento
{
    public function __construct(private EstadoCuentaInfraestructura $cuentas) {}

    /**
     * Deja la suma de los gastos de la tarea igual a su monto de contratación (cero si ya no es de empresa externa).
     * Debe llamarse dentro de una transacción.
     */
    public function sincronizar(User $actor, TareaTrabajo $tarea): ?MovimientoPresupuesto
    {
        $tarea->loadMissing(['mantenimiento' => fn ($q) => $q->withTrashed()->with('activo:id,infraestructura_id')])->load('contratista');
        if ($tarea->mantenimiento_id === null) {
            return null;
        }
        $registrados = MovimientoPresupuesto::query()->where('tarea_trabajo_id', $tarea->id)->lockForUpdate()->get();
        $externa = $tarea->ejecutor === 'contratista' && ! $tarea->trashed();
        // El primer gasto nace al completarse; después solo se corrige (también a cero si pasó a personal interno).
        if ($registrados->isEmpty() && (! $externa || $tarea->estado !== EstadoTareaTrabajo::Completada || $tarea->completada_at === null)) {
            return null;
        }
        $infraestructuraId = $registrados->first()?->infraestructura_id ?? $tarea->mantenimiento?->activo?->infraestructura_id;
        if ($infraestructuraId === null) {
            return null;
        }
        $completada = CarbonImmutable::parse($tarea->completada_at ?? now(), 'UTC')->setTimezone(Zona::ZONA);
        // Las correcciones van al mismo presupuesto del primer gasto; el primero, al del año en que se completó.
        $presupuesto = $registrados->isNotEmpty()
            ? PresupuestoAnual::query()->find($registrados->first()->presupuesto_anual_id)
            : PresupuestoAnual::query()->where('anio', (int) $completada->format('Y'))->first();
        if (! $presupuesto || $presupuesto->estado === 'cerrado' || ! $this->cuentas->tieneAsignacion($presupuesto, (int) $infraestructuraId)) {
            return null;
        }
        $objetivo = ! $externa || $tarea->costo_contratacion === null ? 0 : PresupuestoAnual::centavos($tarea->costo_contratacion);
        $diferencia = $objetivo - (int) $registrados->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
        if ($diferencia === 0) {
            return null;
        }
        $empresa = $tarea->contratista?->nombre ?? 'Empresa externa';
        $descripcion = ($registrados->isEmpty() ? 'Empresa externa' : 'Ajuste del monto de la empresa externa').' · '.$empresa.' · '.$tarea->descripcion;
        $fecha = $registrados->isEmpty() ? $completada->toDateString() : now(Zona::ZONA)->toDateString();

        return GestionPresupuestoAnual::movimiento($actor, $presupuesto, (int) $infraestructuraId, 'mantenimiento', TipoMovimientoPresupuesto::Gasto,
            $descripcion, $fecha, $diferencia, null, ['mantenimiento_id' => $tarea->mantenimiento_id, 'tarea_trabajo_id' => $tarea->id]);
    }

    /**
     * Registra el gasto de las tareas de empresa externa ya completadas que aún no lo tienen (al aplicar este cambio
     * sobre datos existentes). Devuelve cuántos movimientos registró.
     */
    public function sincronizarCompletadas(User $actor): int
    {
        $n = 0;
        TareaTrabajo::query()->whereNotNull('mantenimiento_id')->where('ejecutor', 'contratista')->where('estado', EstadoTareaTrabajo::Completada->value)
            ->whereNotNull('costo_contratacion')->orderBy('id')->get()
            ->each(function (TareaTrabajo $t) use ($actor, &$n) {
                DB::transaction(function () use ($actor, $t, &$n) {
                    if ($this->sincronizar($actor, $t) !== null) {
                        $n++;
                    }
                });
            });

        return $n;
    }
}
