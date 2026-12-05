<?php

namespace App\Queries\Inventario;

use App\Enums\TipoMovimientoMaterial;
use App\Models\Actividad;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Inventario de consumo: materiales usados en una actividad (M5) o un mantenimiento (M6) y los que se pueden consumir.
 * Los costos solo se calculan para quien puede verlos (MaterialPolicy::verCostos); el resto recibe cantidades.
 */
class MaterialesDelTrabajo
{
    /**
     * @return array{usados: Collection<int, array{material: Material, consumido: string, devuelto: string, neto: string, importe: ?string}>,
     *     disponibles: Collection<int, Material>, movimientos: Collection<int, MovimientoMaterial>, verCostos: bool, total: ?string}
     */
    public function de(Actividad|Mantenimiento $contexto, User $actor, bool $puedeRegistrar): array
    {
        $columna = $contexto instanceof Actividad ? 'actividad_id' : 'mantenimiento_id';
        $movimientos = MovimientoMaterial::query()->where($columna, $contexto->getKey())
            ->with(['material:id,codigo,nombre,unidad,area_id,proceso_id', 'actor:id,name'])->orderBy('id')->get();
        $verCostos = false;
        $usados = $movimientos->groupBy('material_id')->map(function (Collection $filas) use ($actor, &$verCostos) {
            $material = $filas->first()->material;
            $consumido = '0.000';
            $devuelto = '0.000';
            $importe = '0.00';
            $costos = $actor->can('verCostos', $material);
            $verCostos = $verCostos || $costos;
            foreach ($filas as $fila) {
                $valor = $fila->importe() ?? '0.00';
                if ($fila->tipo === TipoMovimientoMaterial::Consumo) {
                    $consumido = Cantidades::sumar($consumido, $fila->cantidad);
                    $importe = (string) BigDecimal::of($importe)->plus($valor);
                } else {
                    $devuelto = Cantidades::sumar($devuelto, $fila->cantidad);
                    $importe = (string) BigDecimal::of($importe)->minus($valor);
                }
            }

            return ['material' => $material, 'consumido' => $consumido, 'devuelto' => $devuelto,
                'neto' => Cantidades::restar($consumido, $devuelto), 'importe' => $costos ? $importe : null];
        })->values();

        if ($contexto instanceof Actividad) {
            // Se lee aparte: la ficha puede haber cargado la orden sin su proceso.
            $orden = Operacion::query()->whereKey($contexto->operacion_id)->first(['area_id', 'proceso_id']);
            $areaId = (int) $orden?->area_id;
            $procesoId = $orden?->proceso_id === null ? null : (int) $orden->proceso_id;
        } else {
            $contexto->loadMissing('activo.proceso');
            $areaId = (int) $contexto->areaId();
            $procesoId = $contexto->activo?->proceso_id === null ? null : (int) $contexto->activo->proceso_id;
        }

        return [
            'usados' => $usados,
            'disponibles' => $puedeRegistrar && $areaId > 0
                ? Material::query()->utilizablesEn($areaId, $procesoId)->where('existencia', '>', 0)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia'])
                : collect(),
            'movimientos' => $movimientos,
            'verCostos' => $verCostos,
            'total' => $verCostos ? $usados->reduce(fn (string $t, array $u) => (string) BigDecimal::of($t)->plus($u['importe'] ?? '0.00'), '0.00') : null,
        ];
    }
}
