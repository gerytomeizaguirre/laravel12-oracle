<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\AjustePoscierre;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\ConciliacionFinanciera;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\ReaperturaCierreFinanciero;
use App\Models\ReintegroPago;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\VigenciaCierreFinanciero;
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
    public function __construct(private IndicadoresEconomicos $indicadores, private VigenciaCierreFinanciero $vigencia) {}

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

    /** E2.3C.2 (P5-C1): conteo, filas, huellas de vigencia y totales de una generación comparten fotografía. */
    public function lecturaConsistente(): bool
    {
        return true;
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
            new Columna('gastado', 'Gastado confirmado', 'moneda', 14), new Columna('pagado', 'Pagado neto', 'moneda', 14),
            new Columna('pagado_anulado', 'Pagos anulados', 'moneda', 14), new Columna('reintegrado', 'Reintegrado', 'moneda', 14),
            new Columna('pendiente', 'Pendiente de pago', 'moneda', 14), new Columna('desviacion', 'Desviación (gastado - autorizado)', 'moneda', 14),
            new Columna('desviacion_pct', 'Desviación %', 'porcentaje', 10), new Columna('conciliacion', 'Última conciliación registrada', 'texto', 24),
            new Columna('cierre', 'Cierre financiero', 'texto', 30),
            // D-22: importe certificado por el cierre vigente (fotografía inmutable), ajustes posteriores y situación neta
            // actual (las columnas «Gastado confirmado» y «Pagado neto» de arriba), siempre por separado.
            new Columna('gastado_certificado', 'Gastado certificado al cierre', 'moneda', 14),
            new Columna('pagado_certificado', 'Pagado neto certificado al cierre', 'moneda', 14),
            new Columna('ajustes_poscierre', 'Ajustes posteriores al cierre', 'texto', 24),
        ];
    }

    public function notas(): array
    {
        return [
            'Importes acumulados por orden a la fecha y hora de generación. El período del filtro solo selecciona órdenes (por su fecha límite, de inicio o de registro); no limita compromisos, gastos ni pagos a ese período.',
            'Cada importe está en su moneda; nunca se suman ni convierten monedas distintas.',
            'Gastado: gastos confirmados (los anulados no cuentan). Pagado neto: pagos registrados menos sus reintegros autorizados; los borradores, los cancelados y los pagos anulados no cuentan. Pagos anulados y reintegrado se muestran aparte (B-06): ninguno es un pago negativo. Comprometido: importe neto de compromisos activos y cumplidos. Disponible = autorizado - comprometido.',
            'Una desviación negativa no es un ahorro: puede haber trabajo, compromisos u obligaciones pendientes.',
            'El cierre financiero definitivo sigue pendiente de autorización institucional (RF-086, D-04/D-05): una solicitud pendiente no es un cierre confirmado.',
            'Importe certificado: gastado y pagado neto de la fotografía del cierre vigente, que no cambia. Los ajustes autorizados después del cierre (D-22) se informan aparte y la situación neta actual es la de las columnas «Gastado confirmado» y «Pagado neto». Un cierre reabierto (D-20) conserva su historia pero no certifica la situación actual; un cierre de cancelación (D-24) no finaliza la orden.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Operacion::query()->finanzasVisiblesPara($actor)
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
            ->whereIn('estado', [EstadoCompromiso::Activo->value, EstadoCompromiso::Cumplido->value])
            ->get(['presupuesto_id', 'importe_vigente'])->groupBy('presupuesto_id');
        $gastos = Gasto::query()->whereIn('operacion_id', $ids)->where('estado', EstadoGasto::Confirmado->value)
            ->get(['operacion_id', 'moneda_id', 'importe'])->groupBy('operacion_id');
        // B-06: pagado neto = registrados − reintegros autorizados; los anulados se informan aparte.
        $todosPagos = Pago::query()->whereIn('operacion_id', $ids)->whereIn('estado', [EstadoPago::Registrado->value, EstadoPago::Anulado->value])
            ->get(['id', 'operacion_id', 'moneda_id', 'importe', 'estado']);
        $reintegrado = ReintegroPago::query()->whereIn('pago_id', $todosPagos->where('estado', EstadoPago::Registrado)->modelKeys())
            ->where('estado', ReintegroPago::AUTORIZADO)->get(['pago_id', 'importe'])->groupBy('pago_id')->map(fn ($r) => Dinero::sumar($r->pluck('importe')));
        $pagos = $todosPagos->where('estado', EstadoPago::Registrado)->groupBy('operacion_id');
        $anulados = $todosPagos->where('estado', EstadoPago::Anulado)->groupBy('operacion_id');
        $netos = fn (Collection $filas) => Dinero::restar(Dinero::sumar($filas->pluck('importe')), Dinero::sumar($filas->map(fn ($p) => $reintegrado->get($p->id, '0'))->all()));
        $reintegros = fn (Collection $filas) => Dinero::sumar($filas->map(fn ($p) => $reintegrado->get($p->id, '0'))->all());
        $conciliaciones = ConciliacionFinanciera::query()->whereIn('operacion_id', $ids)->orderByDesc('id')
            ->get(['operacion_id', 'resultado', 'created_at', 'moneda_id', 'autorizado', 'comprometido', 'gastado', 'pagado'])
            ->unique('operacion_id')->keyBy('operacion_id');
        $cierres = CierreFinanciero::query()->whereIn('operacion_id', $ids)->orderByDesc('id')
            ->get(['id', 'operacion_id', 'codigo', 'estado', 'huella', 'justificacion_no_aplica', 'tipo', 'ciclo'])->unique('operacion_id')->keyBy('operacion_id');
        // E2.3C (P5): solo las solicitudes pendientes se recalculan (a lo sumo una por orden).
        $vigencias = $this->vigencia->vigencias($cierres->values());
        // D-20/D-22: cierre vigente = confirmado sin reapertura autorizada; su fotografía es el importe certificado.
        $reabiertos = ReaperturaCierreFinanciero::query()->whereIn('operacion_id', $ids)->where('estado', ReaperturaCierreFinanciero::AUTORIZADA)
            ->pluck('codigo', 'reabierto_cierre_id');
        $certificados = CierreFinanciero::query()->whereIn('cerrada_operacion_id', $ids)->whereNotIn('id', $reabiertos->keys()->all() ?: [0])
            ->with('conciliacion:id,moneda_id,gastado,pagado')->get(['id', 'operacion_id', 'conciliacion_financiera_id'])->keyBy('operacion_id');
        $ajustes = AjustePoscierre::query()->whereIn('operacion_id', $ids)->get(['operacion_id', 'estado'])->groupBy('operacion_id');

        $filas = [];
        foreach ($modelos as $orden) {
            $presupuesto = $presupuestos->get($orden->id);
            $monedaId = $presupuesto?->moneda_id;
            $g = $gastos->get($orden->id, collect())->groupBy('moneda_id');
            $p = $pagos->get($orden->id, collect())->groupBy('moneda_id');
            $a = $anulados->get($orden->id, collect())->groupBy('moneda_id');
            $otras = $g->keys()->merge($p->keys())->merge($a->keys())->unique()->reject(fn ($id) => (int) $id === (int) $monedaId)->sort()->values();
            $actuales = null;
            if ($presupuesto !== null) {
                $lista = $versiones->get($presupuesto->id, collect());
                $aprobada = $lista->first(fn ($v) => $v->estado === EstadoVersionPresupuesto::Aprobada);
                $autorizado = $aprobada === null ? null : (string) Dinero::normalizar($aprobada->total_estimado);
                $comprometido = Dinero::sumar($compromisos->get($presupuesto->id, collect())->pluck('importe_vigente'));
                $gastado = Dinero::sumar($g->get($monedaId, collect())->pluck('importe'));
                $pagado = $netos($p->get($monedaId, collect()));
                $actuales = ['moneda_id' => $monedaId, 'autorizado' => $autorizado, 'comprometido' => $comprometido, 'gastado' => $gastado, 'pagado' => $pagado];
            }
            $cierre = $cierres->get($orden->id);
            $foto = $certificados->get($orden->id)?->conciliacion;
            $deOrden = $ajustes->get($orden->id, collect());
            $comun = ['orden' => $orden->codigo, 'nombre' => $orden->nombre, 'estado' => $orden->estado->etiqueta(),
                'conciliacion' => self::conciliacion($conciliaciones->get($orden->id), $actuales),
                'cierre' => self::cierre($cierre, $cierre === null ? false : ($vigencias[$cierre->id] ?? false), $reabiertos->get($cierre?->id)),
                'ajustes_poscierre' => $deOrden->isEmpty() ? 'Sin ajustes' : $deOrden->where('estado', AjustePoscierre::APLICADO)->count().' aplicado(s) de '
                    .$deOrden->count().' solicitado(s)',
                'gastado_certificado' => null, 'pagado_certificado' => null,
                '_url' => route('operaciones.presupuesto.show', $orden->id)];
            // El importe certificado se informa solo en la fila de la moneda de la fotografía (la del presupuesto).
            $certificado = fn ($moneda) => $foto !== null && (int) $foto->moneda_id === (int) $moneda
                ? ['gastado_certificado' => (string) Dinero::normalizar($foto->gastado), 'pagado_certificado' => (string) Dinero::normalizar($foto->pagado)] : [];

            if ($presupuesto !== null) {
                // Misma regla que ConciliacionEconomica: con importes en otra moneda la desviación no es comparable.
                $desviacion = $autorizado !== null && $otras->isEmpty() ? Dinero::restar($gastado, $autorizado) : null;
                $filas[] = $certificado($monedaId) + $comun + [
                    'moneda' => isset($codigos[$monedaId]) ? Dinero::simbolo($codigos[$monedaId]) : null, 'version' => $aprobada ? 'v'.$aprobada->numero : 'Sin versión aprobada',
                    'estimado' => $lista->first() ? (string) Dinero::normalizar($lista->first()->total_estimado) : null,
                    'autorizado' => $autorizado, 'comprometido' => $comprometido,
                    'disponible' => $autorizado === null ? null : Dinero::restar($autorizado, $comprometido),
                    'gastado' => $gastado, 'pagado' => $pagado, 'pagado_anulado' => Dinero::sumar($a->get($monedaId, collect())->pluck('importe')),
                    'reintegrado' => $reintegros($p->get($monedaId, collect())), 'pendiente' => self::pendiente($gastado, $pagado),
                    'desviacion' => $desviacion, 'desviacion_pct' => $desviacion === null ? null : ConciliacionEconomica::porcentaje($desviacion, $autorizado),
                ];
            }
            foreach ($otras as $otra) {
                $gastado = Dinero::sumar($g->get($otra, collect())->pluck('importe'));
                $pagado = $netos($p->get($otra, collect()));
                $filas[] = $comun + [
                    'moneda' => isset($codigos[$otra]) ? Dinero::simbolo($codigos[$otra]) : null, 'version' => $presupuesto ? 'Otra moneda (no comparable)' : 'Sin presupuesto',
                    'estimado' => null, 'autorizado' => null, 'comprometido' => null, 'disponible' => null,
                    'gastado' => $gastado, 'pagado' => $pagado, 'pagado_anulado' => Dinero::sumar($a->get($otra, collect())->pluck('importe')),
                    'reintegrado' => $reintegros($p->get($otra, collect())), 'pendiente' => self::pendiente($gastado, $pagado),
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
                'disponible' => 'Disponible para comprometer', 'gastado' => 'Gastado confirmado', 'pagado' => 'Pagado neto',
                'pendiente' => 'Pendiente de pago', 'desviacion' => 'Desviación agregada (gastado - autorizado)'] as $campo => $etiqueta) {
                $totales[] = self::total($etiqueta.' · '.Dinero::simbolo($moneda), $m[$campo], 'moneda', Dinero::simbolo($moneda));
            }
        }
        $cierres = $this->vigencia->contarPendientes((clone $consulta)->reorder()->select('operaciones.id'));
        $totales[] = self::total('Solicitudes de cierre pendientes de autorización (no son cierres confirmados)', $cierres['vigentes']);
        if ($cierres['desactualizadas'] > 0) {
            // E2.3C (P5): solo cuando existen, igual que el aviso del panel; no se cuentan entre las pendientes vigentes.
            $totales[] = self::total('Solicitudes de cierre pendientes desactualizadas (datos económicos cambiados; requieren nueva evaluación)', $cierres['desactualizadas']);
        }
        $totales[] = self::total('Cierres financieros confirmados', 'No disponible: sin facultad institucional (D-04/D-05)', 'texto');

        return $totales;
    }

    /** Igual que ConciliacionEconomica: nunca negativo (un pago mayor que el gasto no genera saldo a favor aquí). */
    private static function pendiente(string $gastado, string $pagado): string
    {
        $resto = Dinero::restar($gastado, $pagado);

        return Dinero::esPositivo($resto) ? $resto : '0.00';
    }

    /** @param  array<string, mixed>|null  $actuales  importes actuales en la moneda del presupuesto (null sin presupuesto) */
    private static function conciliacion(?ConciliacionFinanciera $c, ?array $actuales): string
    {
        if ($c === null) {
            return 'Sin evaluación registrada';
        }
        $texto = $c->resultado->etiqueta().' · evaluada el '.$c->created_at->setTimezone(Operacion::ZONA)->format('d/m/Y H:i');
        $cambio = $actuales !== null && ((int) $c->moneda_id !== (int) $actuales['moneda_id']
            || ($c->autorizado === null) !== ($actuales['autorizado'] === null)
            || ($c->autorizado !== null && ! Dinero::iguales($c->autorizado, $actuales['autorizado']))
            || ! Dinero::iguales($c->comprometido, $actuales['comprometido']) || ! Dinero::iguales($c->gastado, $actuales['gastado'])
            || ! Dinero::iguales($c->pagado, $actuales['pagado']));

        return $cambio ? $texto.' · desactualizada: los importes cambiaron después de esta evaluación' : $texto;
    }

    private static function cierre(?CierreFinanciero $c, bool $vigente, ?string $reapertura = null): string
    {
        if ($c?->estado === EstadoCierreFinanciero::Confirmado && $reapertura !== null) {
            return "Cierre financiero {$c->codigo} reabierto por {$reapertura}: conserva su historia, sin validez operativa";
        }
        if ($c?->estado === EstadoCierreFinanciero::Confirmado && $c->esCancelacion()) {
            return "Cierre de cancelación {$c->codigo} confirmado (la orden no se finaliza)";
        }

        return match ($c?->estado) {
            null => 'Sin solicitud de cierre',
            EstadoCierreFinanciero::PendienteAutorizacion => $vigente
                ? "Solicitud {$c->codigo} pendiente de autorización (no confirmado)"
                : "Solicitud {$c->codigo} desactualizada: los datos económicos cambiaron después de solicitarla; requiere nueva evaluación (no confirmado)",
            // B-08: cierre confirmado por un conciliador independiente.
            EstadoCierreFinanciero::Confirmado => "Cierre financiero {$c->codigo} confirmado".($c->esNoAplica() ? ' («no aplica» justificado)' : ''),
            default => "Solicitud {$c->codigo}: ".$c->estado->etiqueta().' (no confirmado)',
        };
    }
}
