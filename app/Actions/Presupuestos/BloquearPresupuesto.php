<?php

namespace App\Actions\Presupuestos;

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
    public function orden(User $actor, Operacion $operacion, string $habilidad = 'gestionarPresupuesto'): Operacion
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
        Gate::forUser($actor)->authorize($habilidad, $operacion);

        return $operacion;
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
