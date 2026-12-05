<?php

namespace App\Queries\Reportes;

use App\Enums\Rol;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Inventario (etapa 2): libro de movimientos de los materiales visibles (Material::visiblePara) registrados en el
 * período. Costos e importes solo para quien ve costos del inventario (Supervisor y Auditor; nunca Administrador ni
 * Operador, B-23). No suma importes entre monedas: cada fila lleva la moneda de su material.
 */
class ReporteInventario extends ReporteConsulta
{
    public function clave(): string
    {
        return 'inventario';
    }

    public function titulo(): string
    {
        return 'Movimientos de inventario';
    }

    public function descripcion(): string
    {
        return 'Entradas, consumos, devoluciones, ajustes y traslados de los materiales de tu alcance, con su saldo resultante.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Material::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'tipo'];
    }

    public function fechas(): array
    {
        return ['registro' => ['etiqueta' => 'Fecha del movimiento', 'descripcion' => 'Movimientos registrados en el período (hora de America/Tegucigalpa).']];
    }

    public function tipos(): array
    {
        return collect(TipoMovimientoMaterial::cases())->mapWithKeys(fn (TipoMovimientoMaterial $t) => [$t->value => $t->etiqueta()])->all();
    }

    private static function costos(User $actor): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Supervisor, Rol::Auditor], true);
    }

    public function columnas(User $actor): array
    {
        return array_values(array_filter([
            new Columna('fecha', 'Fecha', 'fecha_hora', 16), new Columna('material_codigo', 'Código', 'codigo', 14),
            new Columna('material', 'Material', 'texto', 26), new Columna('area', 'Área', 'texto', 16), new Columna('almacen', 'Almacén', 'codigo', 12),
            new Columna('tipo', 'Movimiento', 'texto', 16), new Columna('entrada', 'Entra', 'cantidad', 10), new Columna('salida', 'Sale', 'cantidad', 10),
            new Columna('unidad', 'Unidad', 'texto', 10), new Columna('saldo', 'Saldo', 'cantidad', 11), new Columna('lotes', 'Lotes', 'texto', 18),
            new Columna('origen', 'Trabajo / referencia', 'codigo', 18), new Columna('actor', 'Registró', 'texto', 18),
            self::costos($actor) ? new Columna('moneda', 'Moneda', 'codigo', 8) : null,
            self::costos($actor) ? new Columna('costo', 'Costo unitario', 'texto', 12) : null,
            self::costos($actor) ? new Columna('importe', 'Importe', 'moneda', 12) : null,
        ]));
    }

    public function notas(): array
    {
        return [
            'El libro es inmutable: los errores se corrigen con ajustes o devoluciones, que aparecen como filas propias.',
            'Los importes (cantidad × costo unitario) están en la moneda de cada material y no se suman entre monedas.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $materiales = Material::query()->visiblePara($actor)->select('materiales.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id));
        $consulta = MovimientoMaterial::query()->whereIn('movimientos_material.material_id', $materiales)
            ->when($filtros->tipo, fn (Builder $q, string $t) => $q->where('movimientos_material.tipo', $t))
            ->orderBy('movimientos_material.created_at')->orderBy('movimientos_material.id');

        return self::rango($consulta, 'movimientos_material.created_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['material:id,codigo,nombre,unidad,area_id,almacen_id,moneda_id', 'material.area:id,nombre', 'material.almacen:id,codigo',
            'material.moneda:id,codigo', 'actor:id,name', 'actividad:id,codigo', 'mantenimiento:id,codigo', 'traslado:id,codigo', 'conteo:id,codigo',
            'lotes:lotes_material.id,lotes_material.lote']);
        $costos = self::costos($actor);

        return $modelos->map(function (MovimientoMaterial $m) use ($costos) {
            $cantidad = (string) Cantidades::de($m->cantidad);

            return array_filter([
                'fecha' => Formato::local($m->created_at), 'material_codigo' => $m->material?->codigo, 'material' => $m->material?->nombre,
                'area' => $m->material?->area?->nombre, 'almacen' => $m->material?->almacen?->codigo, 'tipo' => $m->tipo->etiqueta(),
                'entrada' => $m->tipo->suma() ? $cantidad : null, 'salida' => $m->tipo->suma() ? null : $cantidad,
                'unidad' => $m->material?->unidad, 'saldo' => (string) Cantidades::de($m->existencia_resultante),
                'lotes' => $m->lotes->isEmpty() ? null : $m->lotes->map(fn ($l) => $l->lote)->implode(', '),
                'origen' => $m->actividad?->codigo ?? $m->mantenimiento?->codigo ?? $m->traslado?->codigo ?? $m->conteo?->codigo ?? $m->referencia,
                'actor' => $m->actor?->name,
                'moneda' => $costos ? $m->material?->moneda?->codigo : null,
                'costo' => $costos && $m->costo_unitario !== null ? (string) Cantidades::costo($m->costo_unitario) : null,
                'importe' => $costos ? $m->importe() : null,
                '_url' => $m->material ? route('materiales.show', $m->material_id) : null,
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);
        $porTipo = (clone $consulta)->reorder()->toBase()->selectRaw('movimientos_material.tipo as t, count(*) as n')->groupBy('movimientos_material.tipo')->pluck('n', 't');

        return [
            self::total('Total de movimientos', (clone $consulta)->reorder()->count()),
            ...collect($this->tipos())->map(fn ($etiqueta, $valor) => self::total($etiqueta, (int) ($porTipo[$valor] ?? 0)))->values()->all(),
            self::total('Materiales distintos', (int) (clone $consulta)->reorder()->toBase()->distinct()->count('movimientos_material.material_id')),
        ];
    }
}
