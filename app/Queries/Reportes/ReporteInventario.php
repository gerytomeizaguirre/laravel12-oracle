<?php

namespace App\Queries\Reportes;

use App\Enums\Rol;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Inventario (etapa 2): libro de movimientos de los materiales visibles (Material::visiblePara) registrados en el
 * período. Costos, importes y totales de dinero solo para Supervisor y Administrador; nunca para el Operador. No suma
 * importes entre monedas: cada fila lleva la moneda de su material y los totales se separan por moneda.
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
        return ['infraestructura', 'tipo'];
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
        return in_array($actor->rolDefinido(), [Rol::Supervisor, Rol::Administrador], true);
    }

    public function columnas(User $actor): array
    {
        return array_values(array_filter([
            new Columna('fecha', 'Fecha', 'fecha_hora', 16), new Columna('material_codigo', 'Código', 'codigo', 14),
            new Columna('material', 'Material', 'texto', 26), new Columna('infraestructura', 'Infraestructura', 'texto', 16), new Columna('almacen', 'Almacén', 'codigo', 12),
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
            'El valor actual en existencia es la existencia de hoy × el costo promedio de cada material (no depende del período elegido).',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $materiales = Material::query()->visiblePara($actor)->select('materiales.id')
            ->when($filtros->infraestructura, fn (Builder $q) => $q->where('infraestructura_id', $filtros->infraestructura->id));
        $consulta = MovimientoMaterial::query()->whereIn('movimientos_material.material_id', $materiales)
            ->when($filtros->tipo, fn (Builder $q, string $t) => $q->where('movimientos_material.tipo', $t))
            ->orderBy('movimientos_material.created_at')->orderBy('movimientos_material.id');

        return self::rango($consulta, 'movimientos_material.created_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['material:id,codigo,nombre,unidad,infraestructura_id,almacen_id,moneda_id', 'material.infraestructura:id,nombre', 'material.almacen:id,codigo',
            'material.moneda:id,codigo', 'actor:id,name', 'mantenimiento:id,codigo', 'traslado:id,codigo', 'conteo:id,codigo',
            'lotes:lotes_material.id,lotes_material.lote']);
        $costos = self::costos($actor);

        return $modelos->map(function (MovimientoMaterial $m) use ($costos) {
            $cantidad = (string) Cantidades::de($m->cantidad);

            return array_filter([
                'fecha' => Formato::local($m->created_at), 'material_codigo' => $m->material?->codigo, 'material' => $m->material?->nombre,
                'infraestructura' => $m->material?->infraestructura?->nombre, 'almacen' => $m->material?->almacen?->codigo, 'tipo' => $m->tipo->etiqueta(),
                'entrada' => $m->tipo->suma() ? $cantidad : null, 'salida' => $m->tipo->suma() ? null : $cantidad,
                'unidad' => $m->material?->unidad, 'saldo' => (string) Cantidades::de($m->existencia_resultante),
                'lotes' => $m->lotes->isEmpty() ? null : $m->lotes->map(fn ($l) => $l->lote)->implode(', '),
                'origen' => $m->mantenimiento?->codigo ?? $m->traslado?->codigo ?? $m->conteo?->codigo ?? $m->referencia,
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
            ...(self::costos($actor) ? $this->totalesDeDinero($actor, $consulta, $filtros) : []),
        ];
    }

    /**
     * Importe de lo que entró y salió en los movimientos filtrados (cantidad × costo unitario) y valor actual en
     * existencia (existencia × costo promedio) de los materiales visibles de la infraestructura filtrada. Uno por moneda.
     *
     * @return list<array<string, mixed>>
     */
    private function totalesDeDinero(User $actor, Builder $consulta, FiltrosReporte $filtros): array
    {
        $predeterminada = (string) config('moneda.predeterminada', 'GTQ');
        $movimientos = (clone $consulta)->reorder()->with('material:id,moneda_id', 'material.moneda:id,codigo')->get();
        $materiales = Material::query()->visiblePara($actor)->with('moneda:id,codigo')
            ->when($filtros->infraestructura, fn (Builder $q) => $q->where('infraestructura_id', $filtros->infraestructura->id))->get();
        $monedas = $movimientos->map(fn ($m) => $m->material?->moneda?->codigo ?? $predeterminada)
            ->merge($materiales->map(fn ($m) => $m->moneda?->codigo ?? $predeterminada))->unique()->values();
        if ($monedas->isEmpty()) {
            $monedas = collect([$predeterminada]);
        }
        $totales = [];
        foreach ($monedas as $moneda) {
            $sufijo = $monedas->count() > 1 ? ' · '.$moneda : '';
            $deMoneda = $movimientos->filter(fn ($m) => ($m->material?->moneda?->codigo ?? $predeterminada) === $moneda);
            $suma = fn (Collection $lista) => Dinero::sumar($lista->map(fn (MovimientoMaterial $m) => $m->importe() ?? '0'));
            $valor = Dinero::sumar($materiales->filter(fn ($m) => ($m->moneda?->codigo ?? $predeterminada) === $moneda && $m->costo_promedio !== null)
                ->map(fn (Material $m) => Cantidades::importe($m->existencia, $m->costo_promedio) ?? '0'));
            $totales[] = self::total('Importe de entradas'.$sufijo, $suma($deMoneda->filter(fn ($m) => $m->tipo->suma())), 'moneda', $moneda);
            $totales[] = self::total('Importe de salidas'.$sufijo, $suma($deMoneda->reject(fn ($m) => $m->tipo->suma())), 'moneda', $moneda);
            $totales[] = self::total('Valor actual en existencia'.$sufijo, $valor, 'moneda', $moneda);
        }

        return $totales;
    }
}
