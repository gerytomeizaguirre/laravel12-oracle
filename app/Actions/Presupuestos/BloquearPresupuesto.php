<?php

namespace App\Actions\Presupuestos;

use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use App\Models\VersionPresupuesto;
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
     * B-08 (D-05 §3.5): con la orden bloqueada, un cierre financiero confirmado impide nuevos movimientos económicos
     * ordinarios. La reapertura financiera y el ajuste poscierre (§3.7) no tienen mecanismo ratificado. Solo la
     * evaluación de la conciliación (fotografía de lectura) pasa $permitirCerrada.
     */
    public function orden(User $actor, Operacion $operacion, string $habilidad = 'gestionarPresupuesto', bool $permitirCerrada = false): Operacion
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
        Gate::forUser($actor)->authorize($habilidad, $operacion);
        if (! $permitirCerrada) {
            self::exigirSinCierreConfirmado($operacion);
        }

        return $operacion;
    }

    public static function exigirSinCierreConfirmado(Operacion $operacion): void
    {
        if (CierreFinanciero::query()->where('cerrada_operacion_id', $operacion->id)->exists()) {
            throw ValidationException::withMessages(['cierre' => 'La orden tiene el cierre financiero confirmado: no admite nuevos movimientos económicos. La reapertura financiera y los ajustes posteriores al cierre todavía no tienen un procedimiento aprobado (D-05 §3.7).']);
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
