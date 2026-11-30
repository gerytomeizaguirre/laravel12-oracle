<?php

namespace App\Actions\Presupuestos;

use App\Models\AjustePoscierre;
use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\DecisionesFinancieras;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M10.1: orden de bloqueos compatible con M5: operación → presupuesto → versión → partidas → catálogos
 * (moneda/categoría) → solicitud de autorización. Toda escritura bloquea primero la orden y reautoriza sobre la
 * fila bloqueada: una cancelación o un cambio de área concurrentes se serializan y se revalidan.
 */
class BloquearPresupuesto
{
    /**
     * B-08 (D-05 §3.5): con la orden bloqueada, un cierre financiero vigente impide nuevos movimientos económicos
     * ordinarios. Un cierre reabierto (D-20) ya no los impide: la orden vuelve a un ciclo de conciliación. Solo la
     * evaluación de la conciliación y los actos de cierre/reapertura pasan $permitirCerrada.
     *
     * D-22: $poscierre = [acto, id del pago o gasto] identifica un acto de B-05/B-06 que puede ejecutarse en una orden
     * terminal solo si existe un ajuste poscierre autorizado para ese acto y objetivo exactos (ajustePoscierre). En ese
     * caso se autoriza con la habilidad poscierre equivalente (OperacionPolicy::actuarPoscierre), que exige además la
     * decisión D-23 ratificada.
     *
     * @param  array{0: string, 1: int}|null  $poscierre
     */
    public function orden(User $actor, Operacion $operacion, string $habilidad = 'gestionarPresupuesto', bool $permitirCerrada = false, ?array $poscierre = null): Operacion
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
        if ($poscierre !== null && $operacion->estado->terminal()) {
            Gate::forUser($actor)->authorize('actuarPoscierre', [$operacion, $habilidad]);
            if ($this->ajustePoscierre($operacion, ...$poscierre) === null) {
                throw ValidationException::withMessages(['cierre' => 'La orden está cerrada: este acto solo procede con un ajuste posterior al cierre autorizado para este mismo registro.']);
            }

            return $operacion;
        }
        Gate::forUser($actor)->authorize($habilidad, $operacion);
        if (! $permitirCerrada) {
            self::exigirSinCierreConfirmado($operacion);
        }

        return $operacion;
    }

    /** Cierre vigente: impide movimientos ordinarios. El nombre se conserva por sus llamadas (contratos y garantías). */
    public static function exigirSinCierreConfirmado(Operacion $operacion): void
    {
        if (CierreFinanciero::vigenteDe((int) $operacion->id) !== null) {
            throw ValidationException::withMessages(['cierre' => 'La orden tiene el cierre financiero confirmado y vigente: no admite nuevos movimientos económicos. Para corregirlo antes de finalizar la orden, solicita su reapertura (D-20).']);
        }
    }

    /**
     * D-22: ajuste poscierre autorizado (bloqueado) para el acto y objetivo exactos de una orden terminal con cierre
     * vigente, o null. Sin decisión D-23 ratificada nunca devuelve un ajuste.
     */
    public function ajustePoscierre(Operacion $operacion, string $acto, int $objetivo): ?AjustePoscierre
    {
        if (! $operacion->estado->terminal() || DecisionesFinancieras::facultadAjustePoscierre() === null) {
            return null;
        }
        $vigente = CierreFinanciero::vigenteDe((int) $operacion->id);

        return $vigente === null ? null : AjustePoscierre::query()->where('abierto_clave', AjustePoscierre::clave($acto, $objetivo))
            ->where('operacion_id', $operacion->id)->where('cierre_financiero_id', $vigente->id)
            ->where('estado', AjustePoscierre::AUTORIZADO)->lockForUpdate()->first();
    }

    /** D-22: en una orden terminal, el acto pendiente que se decide o retira debe ser el que habilitó ese mismo ajuste. */
    public function exigirMismoAjuste(Operacion $operacion, ?AjustePoscierre $ajuste, mixed $ajusteDelActo): void
    {
        if ($operacion->estado->terminal() && ($ajuste === null || (int) $ajusteDelActo !== (int) $ajuste->id)) {
            throw ValidationException::withMessages(['cierre' => 'La orden está cerrada: este acto no corresponde a un ajuste posterior al cierre autorizado.']);
        }
    }

    /** D-22: el acto subyacente quedó autorizado en esta transacción; el ajuste pasa a «aplicado» (la base lo comprueba). */
    public function aplicarAjuste(?int $ajusteId): void
    {
        if ($ajusteId === null) {
            return;
        }
        $afectadas = AjustePoscierre::query()->whereKey($ajusteId)->where('estado', AjustePoscierre::AUTORIZADO)->toBase()
            ->update(['estado' => AjustePoscierre::APLICADO, 'abierto_clave' => null, 'aplicado_at' => now(), 'updated_at' => now()]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['ajuste' => 'El ajuste posterior al cierre cambió mientras se procesaba. Recarga la ficha.']);
        }
    }

    public function presupuesto(Operacion $operacion): Presupuesto
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->lockForUpdate()->first();
        if ($presupuesto === null) {
            throw ValidationException::withMessages(['presupuesto' => 'La orden todavía no tiene presupuesto.']);
        }

        return $presupuesto->setRelation('operacion', $operacion);
    }

    /** Versión del presupuesto (un ID de otro presupuesto responde 404, sin revelar nada). */
    public function version(Presupuesto $presupuesto, int $versionId): VersionPresupuesto
    {
        return VersionPresupuesto::query()->whereKey($versionId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail()
            ->setRelation('presupuesto', $presupuesto);
    }

    public function exigirBorrador(VersionPresupuesto $version): void
    {
        if (! $version->editable()) {
            throw ValidationException::withMessages([
                'version' => "La versión {$version->numero} está «{$version->estado->etiqueta()}» y no se modifica. Para cambiar importes crea una versión nueva.",
            ]);
        }
    }

    /** Total = suma exacta de los importes de sus partidas (fuente de verdad), recalculado en el servidor. */
    public function recalcular(VersionPresupuesto $version): string
    {
        $total = Dinero::sumar($version->partidas()->toBase()->pluck('importe'));
        if (Dinero::excedeMaximo($total)) {
            throw ValidationException::withMessages(['importe' => 'El total de la versión superaría el máximo admitido ('.Dinero::formatear(Dinero::MAXIMO).').']);
        }
        $version->forceFill(['total_estimado' => $total])->save();

        return $total;
    }
}
