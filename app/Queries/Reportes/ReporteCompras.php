<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoFacturaCompra;
use App\Enums\EstadoOrdenCompra;
use App\Enums\Rol;
use App\Models\OrdenCompra;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Adquisiciones (etapa 2): órdenes de compra visibles (OrdenCompra::visiblePara) emitidas en el período, con lo
 * recibido, facturado y pagado. Importes solo para Supervisor y Auditor, cuyo alcance de consulta coincide con quien ve
 * costos de la compra; nunca para Administrador (B-23) ni Operador. Los importes están en la moneda del presupuesto anual.
 */
class ReporteCompras extends ReporteConsulta
{
    public function clave(): string
    {
        return 'compras';
    }

    public function titulo(): string
    {
        return 'Órdenes de compra';
    }

    public function descripcion(): string
    {
        return 'Órdenes de compra emitidas con su infraestructura, proveedor, estado, recepción, facturación y pagos.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', OrdenCompra::class);
    }

    public function filtros(): array
    {
        return ['infraestructura', 'estado', 'empresa'];
    }

    public function estados(): array
    {
        return collect(EstadoOrdenCompra::cases())->mapWithKeys(fn (EstadoOrdenCompra $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function fechas(): array
    {
        return ['emision' => ['etiqueta' => 'Fecha de emisión', 'descripcion' => 'Órdenes emitidas en el período (hora de America/Tegucigalpa).']];
    }

    private static function costos(User $actor): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Supervisor, Rol::Administrador], true);
    }

    public function columnas(User $actor): array
    {
        return array_values(array_filter([
            new Columna('codigo', 'Orden', 'codigo', 16), new Columna('emitida', 'Emitida', 'fecha_hora', 16),
            new Columna('solicitud', 'Solicitud', 'codigo', 16), new Columna('infraestructura', 'Infraestructura', 'texto', 24),
            new Columna('proveedor', 'Proveedor', 'texto', 24), new Columna('entrega', 'Entrega', 'fecha', 11), new Columna('estado', 'Estado', 'texto', 16),
            new Columna('cotizacion', 'Cotización', 'codigo', 14),
            self::costos($actor) ? new Columna('moneda', 'Moneda', 'codigo', 8) : null,
            self::costos($actor) ? new Columna('total', 'Total', 'moneda', 13) : null,
            self::costos($actor) ? new Columna('recibido', 'Recibido (gasto)', 'moneda', 13) : null,
            self::costos($actor) ? new Columna('facturado', 'Facturado', 'moneda', 13) : null,
            self::costos($actor) ? new Columna('pagado', 'Pagado', 'moneda', 13) : null,
            self::costos($actor) ? new Columna('por_pagar', 'Por pagar', 'moneda', 13) : null,
        ]));
    }

    public function notas(): array
    {
        return [
            'El gasto se registra al recibir; facturas y pagos no crean un segundo gasto.',
            'Facturado y pagado excluyen facturas anuladas.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = OrdenCompra::query()->visiblePara($actor)
            ->when($filtros->infraestructura, fn (Builder $q, $i) => $q->where('ordenes_compra.infraestructura_id', $i->id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('ordenes_compra.estado', $e))
            ->when($filtros->empresa, fn (Builder $q, $e) => $q->where('ordenes_compra.proveedor_id', $e->id))
            ->orderBy('ordenes_compra.emitida_at')->orderBy('ordenes_compra.id');

        return self::rango($consulta, 'ordenes_compra.emitida_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['infraestructura:id,codigo,nombre', 'proveedor:id,razon_social', 'moneda:id,codigo', 'solicitud:id,codigo',
            'cotizacion:id,codigo', 'recepciones:id,orden_compra_id,importe', 'facturas.pagos']);
        $costos = self::costos($actor);

        return $modelos->map(function (OrdenCompra $o) use ($costos) {
            $vigentes = $o->facturas->where('estado', '!=', EstadoFacturaCompra::Anulada);
            $facturado = Dinero::sumar($vigentes->map(fn ($f) => (string) $f->importe));
            $pagado = Dinero::sumar($vigentes->map(fn ($f) => $f->pagado()));

            return array_filter([
                'codigo' => $o->codigo, 'emitida' => Formato::local($o->emitida_at), 'solicitud' => $o->solicitud?->codigo,
                'infraestructura' => $o->infraestructura ? $o->infraestructura->codigo.' · '.$o->infraestructura->nombre : null, 'proveedor' => $o->proveedor?->razon_social,
                'entrega' => $o->fecha_entrega?->toDateString(), 'estado' => $o->estado->etiqueta(), 'cotizacion' => $o->cotizacion?->codigo,
                'moneda' => $costos ? $o->moneda?->codigo : null,
                'total' => $costos ? (string) $o->total : null,
                'recibido' => $costos ? Dinero::sumar($o->recepciones->map(fn ($r) => (string) $r->importe)) : null,
                'facturado' => $costos ? $facturado : null,
                'pagado' => $costos ? $pagado : null,
                'por_pagar' => $costos ? Dinero::restar($facturado, $pagado) : null,
                '_url' => route('ordenes-compra.show', $o->id),
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);
        $porEstado = (clone $consulta)->reorder()->toBase()->selectRaw('ordenes_compra.estado as e, count(*) as n')->groupBy('ordenes_compra.estado')->pluck('n', 'e');

        return [
            self::total('Total de órdenes', (clone $consulta)->reorder()->count()),
            ...collect($this->estados())->map(fn ($etiqueta, $valor) => self::total($etiqueta, (int) ($porEstado[$valor] ?? 0)))->values()->all(),
        ];
    }
}
