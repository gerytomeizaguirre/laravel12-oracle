<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\CompromisoPresupuestario;
use App\Models\Presupuesto;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\Dinero;

/**
 * M10.2: fuente única de cada valor económico de una orden.
 * - estimado: total de la versión vigente (la de mayor número, M10.1);
 * - autorizado: total de la última versión aprobada (null si no hay ninguna);
 * - comprometido: suma del importe vigente de los compromisos «activo» (propuestos, liberados y cancelados no cuentan);
 * - disponible = autorizado − comprometido: capacidad para nuevos compromisos, no dinero en caja.
 * Gasto real y pagado no existen todavía (M10.3/M10.4): nunca se derivan de los compromisos.
 */
class DisponibilidadPresupuestaria
{
    public function versionAutorizada(int $presupuestoId): ?VersionPresupuesto
    {
        return VersionPresupuesto::query()->where('presupuesto_id', $presupuestoId)
            ->where('estado', EstadoVersionPresupuesto::Aprobada->value)->orderByDesc('numero')->first();
    }

    /** Suma exacta de compromisos activos; con $bloquear, bloquea esas filas (dentro de una transacción). */
    public function comprometido(int $presupuestoId, bool $bloquear = false): string
    {
        $consulta = CompromisoPresupuestario::query()->where('presupuesto_id', $presupuestoId)->where('estado', EstadoCompromiso::Activo->value);
        if ($bloquear) {
            $consulta->orderBy('id')->lockForUpdate();
        }

        return Dinero::sumar($consulta->toBase()->pluck('importe_vigente'));
    }

    /** @return array{estimado: string, autorizado: ?string, version_autorizada: ?VersionPresupuesto, comprometido: string, disponible: ?string} */
    public function resumen(Presupuesto $presupuesto): array
    {
        $vigente = $presupuesto->versiones()->orderByDesc('numero')->first(['id', 'numero', 'total_estimado']);
        $autorizada = $this->versionAutorizada((int) $presupuesto->id);
        $comprometido = $this->comprometido((int) $presupuesto->id);
        $autorizado = $autorizada === null ? null : (string) Dinero::normalizar($autorizada->total_estimado);

        return [
            'estimado' => (string) Dinero::normalizar($vigente?->total_estimado),
            'autorizado' => $autorizado,
            'version_autorizada' => $autorizada,
            'comprometido' => $comprometido,
            'disponible' => $autorizado === null ? null : Dinero::restar($autorizado, $comprometido),
        ];
    }
}
