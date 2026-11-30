<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\Dinero;

/**
 * M10.1 (RF-085): autorización presupuestaria sobre el motor de M5.3 (solicitudes_autorizacion, tipo presupuestaria).
 *
 * - Alcance y huella: copia exacta de la versión presentada (moneda, partidas e importes). La versión deja de ser
 *   editable al presentarse, y la decisión comprueba que la huella siga coincidiendo.
 * - Política de requerimiento: no hay umbrales monetarios ni una regla institucional que exija presupuesto a toda
 *   orden (D-05 pendiente). Una orden SIN presupuesto conserva el comportamiento de M5. Una orden CON presupuesto
 *   registrado no inicia su ejecución sin una versión aprobada. Una propuesta posterior pendiente, devuelta o
 *   rechazada no retira la autorización de la versión aprobada anterior (sigue siendo el monto autorizado).
 * - Órdenes ya iniciadas: el requisito solo se evalúa al iniciar; registrar un presupuesto después no bloquea el
 *   trabajo en curso (compatibilidad histórica).
 */
class AutorizacionPresupuestaria
{
    /** @return array{presupuesto_id: int, version_id: int, version_numero: int, moneda: string, total: string, partidas: list<array<string, mixed>>} */
    public function alcance(VersionPresupuesto $version): array
    {
        $presupuesto = Presupuesto::query()->with('moneda:id,codigo')->findOrFail($version->presupuesto_id);
        $partidas = $version->partidas()->get(['id', 'categoria_presupuestaria_id', 'concepto', 'cantidad', 'unidad', 'precio_unitario', 'importe', 'orden']);

        return [
            'presupuesto_id' => (int) $presupuesto->id,
            'version_id' => (int) $version->id,
            'version_numero' => (int) $version->numero,
            'moneda' => (string) $presupuesto->moneda->codigo,
            'total' => Dinero::sumar($partidas->pluck('importe')),
            'partidas' => $partidas->map(fn ($p) => [
                'partida_id' => (int) $p->id,
                'categoria_presupuestaria_id' => (int) $p->categoria_presupuestaria_id,
                'concepto' => (string) $p->concepto,
                'cantidad' => (string) Dinero::normalizar($p->cantidad, 3),
                'unidad' => $p->unidad,
                'precio_unitario' => (string) Dinero::normalizar($p->precio_unitario, 4),
                'importe' => (string) Dinero::normalizar($p->importe),
                'orden' => (int) $p->orden,
            ])->values()->all(),
        ];
    }

    public function huella(array $alcance): string
    {
        return hash('sha256', json_encode($alcance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Planificada → en ejecución con presupuesto registrado: exige una versión aprobada. */
    public function impedimentoParaIniciar(Operacion $operacion): ?string
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->getKey())->first(['id']);
        if ($presupuesto === null) {
            return null;
        }
        if ($presupuesto->versiones()->where('estado', EstadoVersionPresupuesto::Aprobada->value)->exists()) {
            // Un contrato registrado antes del presupuesto tampoco debe iniciar ejecución sin cobertura real.
            $contratos = Contrato::query()->whereHas('proyecto', fn ($q) => $q->where('operacion_id', $operacion->id))
                ->where('estado', EstadoContrato::Formalizado->value)->get(['id', 'valor']);
            if ($contratos->isNotEmpty()) {
                $activos = CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto->id)
                    ->whereIn('contrato_id', $contratos->pluck('id'))
                    ->whereIn('estado', [EstadoCompromiso::Activo->value, EstadoCompromiso::Cumplido->value])
                    ->get(['contrato_id', 'importe_vigente'])->groupBy('contrato_id');
                foreach ($contratos as $contrato) {
                    if (! Dinero::iguales(Dinero::sumar(($activos[$contrato->id] ?? collect())->pluck('importe_vigente')),
                        (string) $contrato->valor)) {
                        return 'No se puede iniciar la ejecución: hay contratos formalizados sin cobertura completa en compromisos activos del presupuesto autorizado.';
                    }
                }
            }

            return null;
        }
        $ultima = $presupuesto->versiones()->orderByDesc('numero')->first(['id', 'numero', 'estado']);

        return 'No se puede iniciar la ejecución: la orden tiene presupuesto y ninguna versión está aprobada ('
            .match ($ultima?->estado) {
                EstadoVersionPresupuesto::Presentada => "la versión {$ultima->numero} está pendiente de autorización presupuestaria",
                EstadoVersionPresupuesto::Devuelta => "la versión {$ultima->numero} fue devuelta para corregir",
                EstadoVersionPresupuesto::Rechazada => "la versión {$ultima->numero} fue rechazada",
                default => 'preséntalo para autorización presupuestaria',
            }.').';
    }
}
