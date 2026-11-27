<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\ConciliacionFinanciera;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Presupuestos\Dinero;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R6 (RF-092, RF-094): situación económica acumulada de las órdenes visibles, solo con presupuestos.consultar (Operador:
 * nunca). Una fila por orden en la moneda de su presupuesto con las definiciones de ConciliacionEconomica (M10.5); los gastos
 * y pagos en otra moneda forman filas aparte, sin conversión, y vuelven no comparable la desviación. Cada magnitud sale de
 * una sola tabla (sin JOIN uno-a-muchos): varios pagos o comprobantes no multiplican el gasto. Los totales por moneda son los
 * de IndicadoresEconomicos (M11.1). Conciliación y cierre se leen de los registros de M10.5: una solicitud de cierre pendiente
 * no es un cierre financiero confirmado, que no existe mientras D-04/D-05 sigan pendientes.
 */
class ReporteEconomico extends ReporteConsulta
{
    public function __construct(private IndicadoresEconomicos $indicadores) {}

    public function clave(): string
    {
        return 'economico';
    }

    public function titulo(): string
    {
        return 'Situación económica y presupuestaria';
    }

    public function descripcion(): string
    {
        return 'Importes acumulados por orden y moneda a la fecha de generación: presupuesto, compromisos, gasto confirmado, pagos registrados, desviación y estado de conciliación.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('presupuestos.consultar') && $actor->can('viewAny', Operacion::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado', 'proyecto'];
    }

    public function fechas(): array
    {
        return [
            'limite' => ['etiqueta' => 'Fecha límite de la orden', 'descripcion' => 'Órdenes cuya fecha límite cae dentro del período; los importes son los acumulados a la fecha de generación.', 'aclaracion' => 'selecciona órdenes; importes acumulados a la fecha de generación, sin limitar movimientos al período'],
            'inicio' => ['etiqueta' => 'Fecha de inicio de la orden', 'descripcion' => 'Órdenes cuya fecha de inicio cae dentro del período; los importes son los acumulados a la fecha de generación.', 'aclaracion' => 'selecciona órdenes; importes acumulados a la fecha de generación, sin limitar movimientos al período'],
            'creacion' => ['etiqueta' => 'Fecha de registro de la orden', 'descripcion' => 'Órdenes registradas dentro del período; los importes son los acumulados a la fecha de generación.', 'aclaracion' => 'selecciona órdenes; importes acumulados a la fecha de generación, sin limitar movimientos al período'],
        ];
    }

    public function estados(): array
    {
        return collect(EstadoOperacion::cases())->mapWithKeys(fn (EstadoOperacion $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function unidad(): string
    {
        return 'órdenes';
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('orden', 'Orden', 'codigo', 16), new Columna('nombre', 'Nombre', 'texto', 28), new Columna('estado', 'Estado técnico', 'texto', 14),
            new Columna('moneda', 'Moneda', 'codigo', 9), new Columna('version', 'Versión aprobada', 'texto', 10),
            new Columna('estimado', 'Estimado vigente', 'moneda', 14), new Columna('autorizado', 'Autorizado', 'moneda', 14),
            new Columna('comprometido', 'Comprometido vigente', 'moneda', 14), new Columna('disponible', 'Disponible para comprometer', 'moneda', 14),
            new Columna('gastado', 'Gastado confirmado', 'moneda', 14), new Columna('pagado', 'Pagado registrado', 'moneda', 14),
            new Columna('pendiente', 'Pendiente de pago', 'moneda', 14), new Columna('desviacion', 'Desviación (gastado - autorizado)', 'moneda', 14),
            new Columna('desviacion_pct', 'Desviación %', 'porcentaje', 10), new Columna('conciliacion', 'Última conciliación registrada', 'texto', 24),
            new Columna('cierre', 'Cierre financiero', 'texto', 30),
        ];
    }

    public function notas(): array
    {
        return [
            'Importes acumulados por orden a la fecha y hora de generación. El período del filtro solo selecciona órdenes (por su fecha límite, de inicio o de registro); no limita compromisos, gastos ni pagos a ese período.',
            'Cada importe está en su moneda; nunca se suman ni convierten monedas distintas.',
            'Gastado: gastos confirmados (los anulados no cuentan). Pagado: pagos registrados (los borradores y cancelados no cuentan). Comprometido: compromisos activos. Disponible = autorizado - comprometido.',
            'Una desviación negativa no es un ahorro: puede haber trabajo, compromisos u obligaciones pendientes.',
            'El cierre financiero definitivo sigue pendiente de autorización institucional (RF-086, D-04/D-05): una solicitud pendiente no es un cierre confirmado.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Operacion::query()->visiblePara($actor)
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
            ->when($filtros->proyecto, fn (Builder $q) => $q->where('operaciones.id', $filtros->proyecto->operacion_id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('operaciones.estado', $e))
            // Solo órdenes con presupuesto, gasto confirmado o pago registrado: cada orden contada produce al menos una fila
            // y no se crean filas de cero para órdenes sin economía.
            ->where(fn (Builder $q) => $q->whereIn('operaciones.id', Presupuesto::query()->select('operacion_id'))
                ->orWhereIn('operaciones.id', Gasto::query()->select('operacion_id')->where('estado', EstadoGasto::Confirmado->value))
                ->orWhereIn('operaciones.id', Pago::query()->select('operacion_id')->where('estado', EstadoPago::Registrado->value)));
        match ($filtros->fecha) {
            'inicio' => self::rango($consulta, 'operaciones.fecha_inicio', $filtros),
            'creacion' => self::rango($consulta, 'operaciones.created_at', $filtros, true),
            default => self::rango($consulta, 'operaciones.fecha_limite', $filtros),
        };

        return $consulta->orderBy('operaciones.codigo')->orderBy('operaciones.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $ids = $modelos->modelKeys();
        $codigos = Moneda::query()->pluck('codigo', 'id');
        $presupuestos = Presupuesto::query()->whereIn('operacion_id', $ids)->get(['id', 'operacion_id', 'moneda_id'])->keyBy('operacion_id');
        $versiones = VersionPresupuesto::query()->whereIn('presupuesto_id', $presupuestos->pluck('id'))
            ->orderByDesc('numero')->get(['presupuesto_id', 'numero', 'estado', 'total_estimado'])->groupBy('presupuesto_id');
        $compromisos = CompromisoPresupuestario::query()->whereIn('presupuesto_id', $presupuestos->pluck('id'))
            ->where('estado', EstadoCompromiso::Activo->value)->get(['presupuesto_id', 'importe_vigente'])->groupBy('presupuesto_id');
        $gastos = Gasto::query()->whereIn('operacion_id', $ids)->where('estado', EstadoGasto::Confirmado->value)
            ->get(['operacion_id', 'moneda_id', 'importe'])->groupBy('operacion_id');
        $pagos = Pago::query()->whereIn('operacion_id', $ids)->where('estado', EstadoPago::Registrado->value)
            ->get(['operacion_id', 'moneda_id', 'importe'])->groupBy('operacion_id');
        $conciliaciones = ConciliacionFinanciera::query()->whereIn('operacion_id', $ids)->orderByDesc('id')
            ->get(['operacion_id', 'resultado', 'created_at'])->unique('operacion_id')->keyBy('operacion_id');
        $cierres = CierreFinanciero::query()->whereIn('operacion_id', $ids)->orderByDesc('id')
            ->get(['operacion_id', 'codigo', 'estado'])->unique('operacion_id')->keyBy('operacion_id');

        $filas = [];
        foreach ($modelos as $orden) {
            $presupuesto = $presupuestos->get($orden->id);
            $monedaId = $presupuesto?->moneda_id;
            $g = $gastos->get($orden->id, collect())->groupBy('moneda_id');
            $p = $pagos->get($orden->id, collect())->groupBy('moneda_id');
            $otras = $g->keys()->merge($p->keys())->unique()->reject(fn ($id) => (int) $id === (int) $monedaId)->sort()->values();
            $comun = ['orden' => $orden->codigo, 'nombre' => $orden->nombre, 'estado' => $orden->estado->etiqueta(),
                'conciliacion' => self::conciliacion($conciliaciones->get($orden->id)), 'cierre' => self::cierre($cierres->get($orden->id)),
                '_url' => route('operaciones.presupuesto.show', $orden->id)];

            if ($presupuesto !== null) {
                $lista = $versiones->get($presupuesto->id, collect());
                $aprobada = $lista->first(fn ($v) => $v->estado === EstadoVersionPresupuesto::Aprobada);
                $autorizado = $aprobada === null ? null : (string) Dinero::normalizar($aprobada->total_estimado);
                $comprometido = Dinero::sumar($compromisos->get($presupuesto->id, collect())->pluck('importe_vigente'));
                $gastado = Dinero::sumar($g->get($monedaId, collect())->pluck('importe'));
                $pagado = Dinero::sumar($p->get($monedaId, collect())->pluck('importe'));
                // Misma regla que ConciliacionEconomica: con importes en otra moneda la desviación no es comparable.
                $desviacion = $autorizado !== null && $otras->isEmpty() ? Dinero::restar($gastado, $autorizado) : null;
                $filas[] = $comun + [
                    'moneda' => $codigos[$monedaId] ?? null, 'version' => $aprobada ? 'v'.$aprobada->numero : 'Sin versión aprobada',
                    'estimado' => $lista->first() ? (string) Dinero::normalizar($lista->first()->total_estimado) : null,
                    'autorizado' => $autorizado, 'comprometido' => $comprometido,
                    'disponible' => $autorizado === null ? null : Dinero::restar($autorizado, $comprometido),
                    'gastado' => $gastado, 'pagado' => $pagado, 'pendiente' => self::pendiente($gastado, $pagado),
                    'desviacion' => $desviacion, 'desviacion_pct' => $desviacion === null ? null : ConciliacionEconomica::porcentaje($desviacion, $autorizado),
                ];
            }
            foreach ($otras as $otra) {
                $gastado = Dinero::sumar($g->get($otra, collect())->pluck('importe'));
                $pagado = Dinero::sumar($p->get($otra, collect())->pluck('importe'));
                $filas[] = $comun + [
                    'moneda' => $codigos[$otra] ?? null, 'version' => $presupuesto ? 'Otra moneda (no comparable)' : 'Sin presupuesto',
                    'estimado' => null, 'autorizado' => null, 'comprometido' => null, 'disponible' => null,
                    'gastado' => $gastado, 'pagado' => $pagado, 'pendiente' => self::pendiente($gastado, $pagado),
                    'desviacion' => null, 'desviacion_pct' => null,
                ];
            }
        }

        return $filas;
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);
        $totales = [self::total('Órdenes con información económica', (clone $consulta)->reorder()->count())];
        foreach ($this->indicadores->consultar((clone $consulta)->reorder()) as $moneda => $m) {
            foreach (['estimado' => 'Estimado vigente', 'autorizado' => 'Autorizado', 'comprometido' => 'Comprometido vigente',
                'disponible' => 'Disponible para comprometer', 'gastado' => 'Gastado confirmado', 'pagado' => 'Pagado registrado',
                'pendiente' => 'Pendiente de pago', 'desviacion' => 'Desviación agregada (gastado - autorizado)'] as $campo => $etiqueta) {
                $totales[] = self::total("{$etiqueta} · {$moneda}", $m[$campo], 'moneda', $moneda);
            }
        }
        $totales[] = self::total('Solicitudes de cierre pendientes de autorización (no son cierres confirmados)', CierreFinanciero::query()
            ->where('estado', EstadoCierreFinanciero::PendienteAutorizacion->value)
            ->whereIn('operacion_id', (clone $consulta)->reorder()->select('operaciones.id'))->count());
        $totales[] = self::total('Cierres financieros confirmados', 'No disponible: sin facultad institucional (D-04/D-05)', 'texto');

        return $totales;
    }

    /** Igual que ConciliacionEconomica: nunca negativo (un pago mayor que el gasto no genera saldo a favor aquí). */
    private static function pendiente(string $gastado, string $pagado): string
    {
        $resto = Dinero::restar($gastado, $pagado);

        return Dinero::esPositivo($resto) ? $resto : '0.00';
    }

    private static function conciliacion(?ConciliacionFinanciera $c): string
    {
        return $c === null ? 'Sin evaluación registrada'
            : $c->resultado->etiqueta().' · evaluada el '.$c->created_at->setTimezone(Operacion::ZONA)->format('d/m/Y H:i');
    }

    private static function cierre(?CierreFinanciero $c): string
    {
        return match ($c?->estado) {
            null => 'Sin solicitud de cierre',
            EstadoCierreFinanciero::PendienteAutorizacion => "Solicitud {$c->codigo} pendiente de autorización (no confirmado)",
            default => "Solicitud {$c->codigo}: ".$c->estado->etiqueta().' (no confirmado)',
        };
    }
}
