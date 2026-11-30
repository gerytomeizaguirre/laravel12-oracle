<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoComprobacion;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\ResultadoConciliacion;
use App\Models\ComprobanteGasto;
use App\Models\ComprobantePago;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\Proyecto;
use App\Models\ReintegroPago;
use App\Models\VersionPresupuesto;
use App\Queries\Operaciones\RequisitosOrden;
use App\Support\Concurrencia\LecturaConsistente;
use App\Support\Presupuestos\Dinero;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * M10.5 (RF-084, RF-086, UX-48): conciliación económica de una orden, calculada a partir de las fuentes de M10.1–M10.4.
 * No crea otra fuente de verdad: cada magnitud sale de una sola tabla y nunca de un JOIN entre tablas uno-a-muchos.
 * - estimado: versión vigente; autorizado: última versión aprobada (DisponibilidadPresupuestaria);
 * - comprometido: compromisos «activo» o «cumplido» (importe neto vigente); disponible = autorizado − comprometido;
 * - gastado: gastos «confirmado»; pagado: pagos «registrado» menos sus reintegros autorizados (B-06: los anulados no
 *   cuentan; pagado neto nunca negativo); pendiente de pago = gastado − pagado (nunca negativo);
 * - remanente comprometido sin gasto = Σ max(0, vigente − gastos confirmados imputados) de compromisos activos y cumplidos;
 * - desviación = gastado − autorizado; porcentaje = desviación / autorizado × 100, 2 decimales HALF_UP («No
 *   calculable» si el autorizado no existe o es cero). Una desviación negativa no es ahorro.
 * Las comprobaciones son de servidor; la huella SHA-256 identifica los datos evaluados para detectar solicitudes
 * obsoletas. Con $bloquear (dentro de una transacción que ya bloqueó la orden) sigue el orden de M10.3/M10.4:
 * presupuesto → contratos → compromisos → gastos → pagos.
 */
class ConciliacionEconomica
{
    public function __construct(private DisponibilidadPresupuestaria $disponibilidad) {}

    /**
     * Evaluación de una orden. Sin $bloquear, recarga la orden dentro de la misma fotografía que sus datos financieros:
     * un modelo recibido antes de abrirla no puede aportar atributos antiguos a una huella nueva.
     *
     * @return array<string, mixed>
     */
    public function evaluar(Operacion $operacion, bool $incluirTecnico = true, bool $bloquear = false): array
    {
        if ($bloquear) {
            return $this->calcular($operacion, $this->adquirir($operacion, true), $incluirTecnico);
        }

        return LecturaConsistente::ejecutar(function () use ($operacion, $incluirTecnico) {
            $actual = Operacion::query()->findOrFail($operacion->getKey());

            return $this->calcular($actual, $this->adquirir($actual, false), $incluirTecnico);
        });
    }

    /**
     * E2.3C.2 (P5-C2): evaluación de varias órdenes con los datos financieros cargados por lotes (una consulta por tabla
     * para todas las órdenes) y el mismo cálculo que evaluar(); el resultado y la huella de cada orden son idénticos.
     * El requisito técnico sigue consultándose por orden (RequisitosOrden). Recarga las órdenes por lote dentro de la
     * misma fotografía de lectura, incluso cuando la colección recibida ya estaba cargada.
     *
     * @param  Collection<int, Operacion>  $operaciones
     * @return array<int, array<string, mixed>> id de orden → evaluación
     */
    public function evaluarVarias(Collection $operaciones, bool $incluirTecnico = true): array
    {
        if ($operaciones->isEmpty()) {
            return [];
        }

        return LecturaConsistente::ejecutar(function () use ($operaciones, $incluirTecnico) {
            $ids = $operaciones->pluck('id')->unique()->values()->all();
            $actuales = Operacion::query()->whereIn('id', $ids)->get()->keyBy('id');
            if ($actuales->count() !== count($ids)) {
                throw (new ModelNotFoundException)->setModel(Operacion::class, array_diff($ids, $actuales->keys()->all()));
            }
            $datos = $this->adquirirVarias($actuales->values());
            $evaluaciones = [];
            foreach ($operaciones as $operacion) {
                $actual = $actuales->get($operacion->id);
                $evaluaciones[$operacion->id] ??= $this->calcular($actual, $datos[$operacion->id], $incluirTecnico);
            }

            return $evaluaciones;
        });
    }

    /**
     * Datos financieros de una orden. Con $bloquear sigue el orden de bloqueo de M10.3/M10.4.
     *
     * @return array<string, mixed>
     */
    private function adquirir(Operacion $operacion, bool $bloquear): array
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->with('moneda:id,codigo')->first();
        $contratoIds = collect([
            ...Contrato::query()->whereHas('proyecto', fn ($q) => $q->where('operacion_id', $operacion->id))->pluck('id'),
            ...CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto?->id ?? 0)->whereNotNull('contrato_id')->pluck('contrato_id'),
            ...Gasto::query()->where('operacion_id', $operacion->id)->whereNotNull('contrato_id')->pluck('contrato_id'),
        ])->unique()->sort()->values();
        $contratos = Contrato::query()->whereIn('id', $contratoIds)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'codigo', 'estado', 'version', 'valor', 'moneda']);
        $compromisos = CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto?->id ?? 0)->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->get(['id', 'codigo', 'estado', 'importe_vigente', 'contrato_id']);
        $gastos = Gasto::query()->where('operacion_id', $operacion->id)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'codigo', 'estado', 'importe', 'moneda_id', 'compromiso_presupuestario_id', 'contrato_id']);
        $pagos = Pago::query()->where('operacion_id', $operacion->id)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'codigo', 'estado', 'importe', 'gasto_id', 'moneda_id']);
        // Conteos por agregado (sin cargar archivos ni multiplicar filas).
        $reintegros = ReintegroPago::query()->whereIn('pago_id', $pagos->modelKeys())->where('estado', ReintegroPago::AUTORIZADO)->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->get(['id', 'pago_id', 'importe']);
        $comprobantesGasto = ComprobanteGasto::query()->whereIn('gasto_id', $gastos->modelKeys())->toBase()
            ->selectRaw('gasto_id, count(*) as n')->groupBy('gasto_id')->pluck('n', 'gasto_id')->all();
        $comprobantesPago = ComprobantePago::query()->whereIn('pago_id', $pagos->modelKeys())->toBase()
            ->selectRaw('pago_id, count(*) as n')->groupBy('pago_id')->pluck('n', 'pago_id')->all();
        $versiones = $presupuesto === null ? collect() : $presupuesto->versiones()->orderByDesc('numero')
            ->get(['id', 'numero', 'estado', 'total_estimado']);
        $autorizada = $presupuesto === null ? null : $this->disponibilidad->versionAutorizada((int) $presupuesto->id);

        return compact('presupuesto', 'contratos', 'compromisos', 'gastos', 'pagos', 'reintegros', 'comprobantesGasto', 'comprobantesPago', 'versiones', 'autorizada');
    }

    /**
     * Los mismos datos que adquirir() (sin bloqueos) para varias órdenes: mismas columnas, mismos filtros y mismo orden
     * relativo de filas, repartidos por orden. Cada colección por orden conserva el orden de su consulta individual.
     *
     * @param  Collection<int, Operacion>  $operaciones
     * @return array<int, array<string, mixed>>
     */
    private function adquirirVarias(Collection $operaciones): array
    {
        $ids = $operaciones->pluck('id')->unique()->values()->all();
        $presupuestos = Presupuesto::query()->whereIn('operacion_id', $ids)->with('moneda:id,codigo')->get()->keyBy('operacion_id');
        $presupuestoIds = $presupuestos->modelKeys();
        $proyectos = Proyecto::query()->whereIn('operacion_id', $ids)->get(['id', 'operacion_id']);
        $contratosProyecto = Contrato::query()->whereIn('proyecto_id', $proyectos->modelKeys())->get(['id', 'proyecto_id'])->groupBy('proyecto_id');
        $compromisos = CompromisoPresupuestario::query()->whereIn('presupuesto_id', $presupuestoIds)->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'importe_vigente', 'contrato_id', 'presupuesto_id'])->groupBy('presupuesto_id');
        $gastos = Gasto::query()->whereIn('operacion_id', $ids)->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'importe', 'moneda_id', 'compromiso_presupuestario_id', 'contrato_id', 'operacion_id'])->groupBy('operacion_id');
        $pagos = Pago::query()->whereIn('operacion_id', $ids)->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'importe', 'gasto_id', 'moneda_id', 'operacion_id'])->groupBy('operacion_id');
        $reintegros = ReintegroPago::query()->whereIn('pago_id', $pagos->flatten()->pluck('id')->all())->where('estado', ReintegroPago::AUTORIZADO)
            ->orderBy('id')->get(['id', 'pago_id', 'importe']);
        $comprobantesGasto = ComprobanteGasto::query()->whereIn('gasto_id', $gastos->flatten()->pluck('id')->all())->toBase()
            ->selectRaw('gasto_id, count(*) as n')->groupBy('gasto_id')->pluck('n', 'gasto_id')->all();
        $comprobantesPago = ComprobantePago::query()->whereIn('pago_id', $pagos->flatten()->pluck('id')->all())->toBase()
            ->selectRaw('pago_id, count(*) as n')->groupBy('pago_id')->pluck('n', 'pago_id')->all();
        $versiones = VersionPresupuesto::query()->whereIn('presupuesto_id', $presupuestoIds)->orderByDesc('numero')
            ->get(['id', 'numero', 'estado', 'total_estimado', 'presupuesto_id'])->groupBy('presupuesto_id');

        $porOrden = [];
        $contratoIds = [];
        foreach ($operaciones as $operacion) {
            $presupuesto = $presupuestos->get($operacion->id);
            $deCompromisos = $presupuesto === null ? collect() : $compromisos->get($presupuesto->id, collect());
            $deGastos = $gastos->get($operacion->id, collect());
            $dePagos = $pagos->get($operacion->id, collect());
            $deVersiones = $presupuesto === null ? collect() : $versiones->get($presupuesto->id, collect())->values();
            $contratoIds[$operacion->id] = collect([
                ...$proyectos->where('operacion_id', $operacion->id)->flatMap(fn ($p) => $contratosProyecto->get($p->id, collect())->pluck('id')),
                ...$deCompromisos->whereNotNull('contrato_id')->pluck('contrato_id'),
                ...$deGastos->whereNotNull('contrato_id')->pluck('contrato_id'),
            ])->unique()->sort()->values();
            $porOrden[$operacion->id] = [
                'presupuesto' => $presupuesto, 'compromisos' => $deCompromisos->values(), 'gastos' => $deGastos->values(), 'pagos' => $dePagos->values(),
                'reintegros' => $reintegros->whereIn('pago_id', $dePagos->pluck('id')->all())->values(),
                'comprobantesGasto' => array_intersect_key($comprobantesGasto, array_flip($deGastos->pluck('id')->all())),
                'comprobantesPago' => array_intersect_key($comprobantesPago, array_flip($dePagos->pluck('id')->all())),
                'versiones' => $deVersiones,
                // Misma fila que DisponibilidadPresupuestaria::versionAutorizada: la aprobada de mayor número.
                'autorizada' => $deVersiones->first(fn (VersionPresupuesto $v) => $v->estado === EstadoVersionPresupuesto::Aprobada),
            ];
        }
        $contratos = Contrato::query()->whereIn('id', collect($contratoIds)->flatten()->unique()->values())->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'version', 'valor', 'moneda']);
        foreach ($porOrden as $id => &$datos) {
            $propios = array_flip($contratoIds[$id]->all());
            $datos['contratos'] = $contratos->filter(fn (Contrato $c) => isset($propios[$c->id]))->values();
        }
        unset($datos);

        return $porOrden;
    }

    /**
     * Cálculo puro (sin consultas financieras) de importes, comprobaciones, resultado y huella: única definición, común a
     * evaluar() y evaluarVarias(). Solo consulta las monedas ajenas y, con $incluirTecnico, el requisito técnico.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function calcular(Operacion $operacion, array $datos, bool $incluirTecnico): array
    {
        [
            'presupuesto' => $presupuesto, 'contratos' => $contratos, 'compromisos' => $compromisos, 'gastos' => $gastos, 'pagos' => $pagos,
            'reintegros' => $reintegros, 'comprobantesGasto' => $comprobantesGasto, 'comprobantesPago' => $comprobantesPago, 'versiones' => $versiones,
            'autorizada' => $autorizada,
        ] = $datos;
        // B-06: neto de cada pago registrado = importe − reintegros autorizados (nunca negativo: la base lo impide).
        $reintegradoPago = $reintegros->groupBy('pago_id')->map(fn ($r) => Dinero::sumar($r->pluck('importe')));
        $neto = fn (Pago $p) => Dinero::restar($p->importe, $reintegradoPago->get($p->id, '0'));
        $sumaNeta = fn (Collection $filas) => Dinero::sumar($filas->map($neto)->all());
        $comprobantesGasto = collect($comprobantesGasto);
        $comprobantesPago = collect($comprobantesPago);

        $aplica = $presupuesto !== null || $gastos->isNotEmpty() || $compromisos->isNotEmpty() || $pagos->isNotEmpty() || $contratos->isNotEmpty();
        $monedaId = $presupuesto?->moneda_id;
        $codigo = $presupuesto?->moneda?->codigo;
        $vigente = $versiones->first();

        $confirmados = $gastos->filter(fn (Gasto $g) => $g->estado === EstadoGasto::Confirmado);
        $registrados = $pagos->filter(fn (Pago $p) => $p->estado === EstadoPago::Registrado);
        $enMoneda = fn (Collection $filas) => $filas->filter(fn ($f) => (int) $f->moneda_id === (int) $monedaId);
        $otrasMonedas = $this->otrasMonedas($confirmados, $registrados, $monedaId, $sumaNeta);

        $autorizado = $autorizada === null ? null : (string) Dinero::normalizar($autorizada->total_estimado);
        $comprometido = Dinero::sumar($compromisos->filter(fn ($c) => in_array($c->estado,
            [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido], true))->pluck('importe_vigente'));
        $gastado = Dinero::sumar($enMoneda($confirmados)->pluck('importe'));
        $pagado = $sumaNeta($enMoneda($registrados));
        $pendiente = Dinero::esPositivo(Dinero::restar($gastado, $pagado)) ? Dinero::restar($gastado, $pagado) : '0.00';
        $gastadoPorCompromiso = $confirmados->groupBy('compromiso_presupuestario_id')->map(fn ($g) => Dinero::sumar($g->pluck('importe')));
        $remanentes = $compromisos->filter(fn ($c) => in_array($c->estado,
            [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido], true))->mapWithKeys(function (CompromisoPresupuestario $c) use ($gastadoPorCompromiso) {
                $resto = Dinero::restar($c->importe_vigente, $gastadoPorCompromiso->get($c->id, '0'));

                return [$c->id => Dinero::esPositivo($resto) ? $resto : '0.00'];
            });
        $comparable = $autorizado !== null && $otrasMonedas === [];
        $desviacion = $comparable ? Dinero::restar($gastado, $autorizado) : null;

        $importes = [
            'estimado' => $vigente === null ? null : (string) Dinero::normalizar($vigente->total_estimado),
            'autorizado' => $autorizado, 'comprometido' => $comprometido, 'gastado' => $gastado, 'pagado' => $pagado,
            'pendiente_pago' => $pendiente, 'disponible' => $autorizado === null ? null : Dinero::restar($autorizado, $comprometido),
            'remanente_compromisos' => Dinero::sumar($remanentes->values()), 'desviacion' => $desviacion,
            'desviacion_pct' => $desviacion === null ? null : self::porcentaje($desviacion, $autorizado),
        ];
        $indicadores = [
            ['etiqueta' => 'Comprometido frente al autorizado', 'valor' => $autorizado === null ? null : self::porcentaje($comprometido, $autorizado)],
            ['etiqueta' => 'Gasto frente al comprometido', 'valor' => self::porcentaje($gastado, $comprometido)],
            ['etiqueta' => 'Pagado frente al gasto', 'valor' => self::porcentaje($pagado, $gastado)],
        ];

        $comprobaciones = $aplica ? [
            $this->cobertura($presupuesto, $vigente, $autorizada, $autorizado, $comprometido, $gastado, $comparable,
                $gastos->isNotEmpty() || $compromisos->isNotEmpty() || $contratos->isNotEmpty() || $pagos->isNotEmpty(),
                $operacion->estado === EstadoOperacion::Cancelada),
            $this->moneda($codigo, $otrasMonedas, $contratos, $monedaId === null),
            $this->compromisos($compromisos, $remanentes, $contratos, $confirmados),
            $this->gastos($gastos, $confirmados),
            $this->pagos($confirmados, $pagos, $registrados, $neto, $sumaNeta),
            $this->contratos($contratos),
            $this->evidencias($confirmados, $registrados, $comprobantesGasto, $comprobantesPago),
        ] : [self::comprobacion('presupuesto', 'Cobertura presupuestaria', EstadoComprobacion::NoAplica,
            'La orden no tiene presupuesto ni movimientos económicos. Según la política actual el presupuesto no es obligatorio (D-04); no se crea un presupuesto por cero.')];
        if ($incluirTecnico) {
            $comprobaciones[] = $this->tecnico($operacion);
        }
        // Informativa: no interviene en el resultado ni depende del estado de la solicitud (B-08).
        $comprobaciones[] = self::comprobacion('autorizacion', 'Autorización del cierre', EstadoComprobacion::Pendiente,
            'El cierre financiero lo confirma un conciliador designado, distinto de quien lo solicita y de quien autorizó pagos de la orden (D-05 §3.5). Ser Administrador o aprobador técnico no concede esa facultad.');

        $verificables = array_filter($comprobaciones, fn ($c) => $c['clave'] !== 'autorizacion');
        $estados = array_column($verificables, 'estado');
        $resultado = match (true) {
            ! $aplica => ResultadoConciliacion::NoAplica,
            in_array(EstadoComprobacion::Bloqueado, $estados, true) => ResultadoConciliacion::Bloqueado,
            in_array(EstadoComprobacion::Pendiente, $estados, true) => ResultadoConciliacion::Pendiente,
            default => ResultadoConciliacion::Conciliado,
        };

        $huella = hash('sha256', json_encode([
            'operacion' => [$operacion->id, $operacion->estado->value],
            'presupuesto' => [$presupuesto?->id, $monedaId, $autorizada?->id, $autorizado, $versiones->map(fn ($v) => [$v->id, $v->estado->value, (string) $v->total_estimado])->all()],
            'contratos' => $contratos->map(fn ($c) => [$c->id, $c->estado->value, $c->version, (string) $c->valor, $c->moneda])->all(),
            'compromisos' => $compromisos->map(fn ($c) => [$c->id, $c->estado->value, (string) $c->importe_vigente, $c->contrato_id])->all(),
            'gastos' => $gastos->map(fn ($g) => [$g->id, $g->estado->value, (string) $g->importe, $g->moneda_id, $g->compromiso_presupuestario_id])->all(),
            'pagos' => $pagos->map(fn ($p) => [$p->id, $p->estado->value, (string) $p->importe, $p->gasto_id, $p->moneda_id])->all(),
            'reintegros' => $reintegros->map(fn ($r) => [$r->id, $r->pago_id, (string) $r->importe])->all(),
            'comprobantes' => [$comprobantesGasto->all(), $comprobantesPago->all()],
            'comprobaciones' => array_map(fn ($c) => [$c['clave'], $c['estado']->value], $comprobaciones),
        ], JSON_THROW_ON_ERROR));

        return [
            'aplica' => $aplica, 'presupuesto_id' => $presupuesto?->id, 'resultado' => $resultado, 'moneda' => $codigo, 'moneda_id' => $monedaId,
            'version_autorizada' => $autorizada, 'version_vigente' => $vigente, 'importes' => $importes, 'otras_monedas' => $otrasMonedas,
            'interpretacion' => self::interpretar($desviacion, $resultado), 'indicadores' => $indicadores,
            'comprobaciones' => $comprobaciones, 'huella' => $huella,
        ];
    }

    /** Porcentaje exacto (2 decimales, HALF_UP) de $parte sobre $base; null si la base no es positiva. */
    public static function porcentaje(string $parte, ?string $base): ?string
    {
        if ($base === null || ! Dinero::esPositivo($base)) {
            return null;
        }

        return (string) BigDecimal::of($parte)->multipliedBy(100)->dividedBy(BigDecimal::of($base), 2, RoundingMode::HALF_UP);
    }

    private static function interpretar(?string $desviacion, ResultadoConciliacion $resultado): string
    {
        if ($desviacion === null) {
            return 'No calculable: sin versión aprobada, autorizado en cero o importes en monedas distintas (no se convierten).';
        }
        if (Dinero::esPositivo($desviacion)) {
            return 'Exceso: el gasto real supera lo autorizado. No se regulariza automáticamente; requiere una decisión formal.';
        }
        if (Dinero::iguales($desviacion, '0')) {
            return 'El gasto real es igual a lo autorizado.';
        }

        return $resultado === ResultadoConciliacion::Conciliado
            ? 'Gasto inferior a lo autorizado. No es un ahorro confirmado mientras el cierre financiero no se autorice.'
            : 'Gasto inferior a lo autorizado. No es ahorro: puede haber trabajo, compromisos u obligaciones pendientes.';
    }

    /** @return array<string, array{gastado: string, pagado: string}> importes confirmados en monedas distintas de la del presupuesto */
    private function otrasMonedas(Collection $confirmados, Collection $registrados, ?int $monedaId, \Closure $sumaNeta): array
    {
        $ajenos = fn (Collection $filas) => $filas->filter(fn ($f) => (int) $f->moneda_id !== (int) $monedaId)->groupBy('moneda_id');
        $g = $ajenos($confirmados);
        $p = $ajenos($registrados);
        $ids = $g->keys()->merge($p->keys())->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        $codigos = Moneda::query()->whereIn('id', $ids)->pluck('codigo', 'id');

        return $ids->sort()->mapWithKeys(fn ($id) => [$codigos[$id] ?? (string) $id => [
            'gastado' => Dinero::sumar($g->get($id, collect())->pluck('importe')),
            'pagado' => $sumaNeta($p->get($id, collect())),
        ]])->all();
    }

    private function cobertura(?Presupuesto $presupuesto, $vigente, $autorizada, ?string $autorizado, string $comprometido, string $gastado, bool $comparable, bool $movimientos, bool $cancelada = false): array
    {
        $clave = 'presupuesto';
        $etiqueta = 'Cobertura presupuestaria';
        if ($presupuesto === null) {
            return self::comprobacion($clave, $etiqueta, $movimientos ? EstadoComprobacion::Bloqueado : EstadoComprobacion::NoAplica,
                'Hay movimientos económicos sin presupuesto: es una inconsistencia, no una autorización implícita.');
        }
        $presentada = $vigente !== null && $vigente->estado === EstadoVersionPresupuesto::Presentada;
        if ($autorizada === null) {
            // D-24: una orden cancelada con presupuesto nunca aprobado (ni presentado) y sin movimientos no tiene
            // autorización que conciliar.
            return $cancelada && ! $movimientos && ! $presentada
                ? self::comprobacion($clave, $etiqueta, EstadoComprobacion::Correcto, 'Orden cancelada con un presupuesto que nunca se aprobó y sin movimientos económicos: no hay autorización que conciliar.')
                : self::comprobacion($clave, $etiqueta, EstadoComprobacion::Bloqueado, 'Hay un presupuesto sin autorización: ninguna versión está aprobada.');
        }
        if ($presentada) {
            return self::comprobacion($clave, $etiqueta, EstadoComprobacion::Bloqueado,
                "La versión {$vigente->numero} está presentada y pendiente de decisión: el cierre no puede usar una autorización que podría cambiar.");
        }
        if ($comparable && Dinero::mayorQue($gastado, $autorizado)) {
            return self::comprobacion($clave, $etiqueta, EstadoComprobacion::Bloqueado,
                'Exceso: el gasto confirmado ('.Dinero::formatear($gastado).') supera lo autorizado ('.Dinero::formatear($autorizado).'). No se regulariza automáticamente.');
        }
        if (Dinero::mayorQue($comprometido, $autorizado)) {
            return self::comprobacion($clave, $etiqueta, EstadoComprobacion::Bloqueado, 'Lo comprometido supera lo autorizado: requiere una decisión formal.');
        }
        $nota = $vigente !== null && $vigente->id !== $autorizada->id && $vigente->estado === EstadoVersionPresupuesto::Borrador
            ? " La versión {$vigente->numero} en borrador no cambia lo autorizado." : '';

        return self::comprobacion($clave, $etiqueta, EstadoComprobacion::Correcto, "Versión {$autorizada->numero} aprobada; gasto y comprometido dentro de lo autorizado.".$nota);
    }

    private function moneda(?string $codigo, array $otras, Collection $contratos, bool $sinPresupuesto): array
    {
        $contratosAjenos = $codigo === null ? collect() : $contratos->filter(fn (Contrato $c) => $c->moneda !== $codigo);
        if ($otras !== [] || $contratosAjenos->isNotEmpty()) {
            return self::comprobacion('moneda', 'Moneda coherente', EstadoComprobacion::Bloqueado,
                'Inconsistencia de moneda: hay importes en '.implode(', ', array_unique([...array_keys($otras), ...$contratosAjenos->pluck('moneda')->all()]))
                ." distintos de {$codigo}. No se suman ni se convierten sin una política aprobada.");
        }

        return $sinPresupuesto
            ? self::comprobacion('moneda', 'Moneda coherente', EstadoComprobacion::NoAplica, 'Sin presupuesto no hay moneda de referencia.')
            : self::comprobacion('moneda', 'Moneda coherente', EstadoComprobacion::Correcto, "Todos los importes están en {$codigo}.");
    }

    private function compromisos(Collection $compromisos, Collection $remanentes, Collection $contratos, Collection $confirmados): array
    {
        $etiqueta = 'Compromisos';
        if ($compromisos->isEmpty()) {
            return self::comprobacion('compromisos', $etiqueta, EstadoComprobacion::NoAplica, 'La orden no tiene compromisos.');
        }
        $inactivos = $compromisos->reject(fn ($c) => in_array($c->estado,
            [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido], true))->pluck('id');
        $huerfanos = $confirmados->filter(fn ($g) => $g->compromiso_presupuestario_id === null || $inactivos->contains($g->compromiso_presupuestario_id));
        if ($huerfanos->isNotEmpty()) {
            return self::comprobacion('compromisos', $etiqueta, EstadoComprobacion::Bloqueado,
                'Gastos confirmados sin compromiso vigente o cumplido que los respalde: '.$huerfanos->pluck('codigo')->implode(', ').'.');
        }
        $propuestos = $compromisos->where('estado', EstadoCompromiso::Propuesto);
        $conResto = $compromisos->filter(fn ($c) => in_array($c->estado,
            [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido], true) && Dinero::esPositivo($remanentes[$c->id]));
        $motivos = [];
        if ($propuestos->isNotEmpty()) {
            $motivos[] = 'compromisos propuestos sin resolver ('.$propuestos->pluck('codigo')->implode(', ').'): actívalos o cancélalos';
        }
        foreach ($conResto as $c) {
            $contrato = $c->contrato_id === null ? null : $contratos->firstWhere('id', $c->contrato_id);
            $motivos[] = "{$c->codigo} conserva ".Dinero::formatear($remanentes[$c->id]).' comprometidos sin gasto reconocido'
                .match (true) {
                    $contrato !== null => ' (contractual: no se libera sin resolución contractual)',
                    // B-07 (D-16): el remanente de un cumplido nunca se libera solo; se corrige o se libera con su autorización.
                    $c->estado === EstadoCompromiso::Cumplido => ' (cumplido con remanente tras una anulación: registra el gasto corrector o solicita su liberación con evidencia)',
                    default => ' (si no se ejecutará, redúcelo o libéralo con su motivo)',
                };
        }
        if ($motivos !== []) {
            return self::comprobacion('compromisos', $etiqueta, EstadoComprobacion::Pendiente, ucfirst(implode('; ', $motivos)).'.');
        }

        return self::comprobacion('compromisos', $etiqueta, EstadoComprobacion::Correcto,
            'Los compromisos activos y cumplidos están completamente respaldados por gastos confirmados; su historial se conserva y no se liberan para mostrar cero.');
    }

    private function gastos(Collection $gastos, Collection $confirmados): array
    {
        $borradores = $gastos->where('estado', EstadoGasto::Borrador)->count();
        $nota = $borradores > 0 ? " Hay {$borradores} gasto(s) en borrador: no son costo y no se cuentan." : '';
        if ($confirmados->isEmpty()) {
            return self::comprobacion('gastos', 'Gastos', EstadoComprobacion::NoAplica, 'Sin gastos confirmados.'.$nota);
        }

        return self::comprobacion('gastos', 'Gastos', EstadoComprobacion::Correcto, $confirmados->count().' gasto(s) confirmado(s); los anulados se conservan sin contar.'.$nota);
    }

    private function pagos(Collection $confirmados, Collection $pagos, Collection $registrados, \Closure $neto, \Closure $sumaNeta): array
    {
        $etiqueta = 'Pagos';
        // Un pago reintegrado por completo (neto cero) puede quedar en un gasto anulado (D-07): ya no es un desembolso vigente.
        $sinGastoVigente = $registrados->filter(fn ($p) => Dinero::esPositivo($neto($p)))->reject(fn ($p) => $confirmados->contains('id', $p->gasto_id));
        $pagadoGasto = fn ($g) => $sumaNeta($registrados->where('gasto_id', $g->id));
        $exceso = $confirmados->filter(fn ($g) => Dinero::mayorQue($pagadoGasto($g), $g->importe));
        if ($sinGastoVigente->isNotEmpty() || $exceso->isNotEmpty()) {
            return self::comprobacion('pagos', $etiqueta, EstadoComprobacion::Bloqueado, 'Registros inconsistentes: '.implode('; ', array_filter([
                $sinGastoVigente->isNotEmpty() ? 'pagos sin gasto confirmado vigente ('.$sinGastoVigente->pluck('codigo')->implode(', ').')' : null,
                $exceso->isNotEmpty() ? 'pagos superiores al gasto ('.$exceso->pluck('codigo')->implode(', ').')' : null,
            ])).'.');
        }
        $motivos = [];
        $conSaldo = $confirmados->filter(fn ($g) => Dinero::mayorQue($g->importe, $pagadoGasto($g)));
        foreach ($conSaldo as $g) {
            $motivos[] = "existe un gasto pendiente de pago: {$g->codigo} (saldo ".Dinero::formatear(Dinero::restar($g->importe, $pagadoGasto($g))).')';
        }
        $borradores = $pagos->where('estado', EstadoPago::Borrador);
        if ($borradores->isNotEmpty()) {
            $motivos[] = 'pagos en borrador sin resolver ('.$borradores->pluck('codigo')->implode(', ').'): regístralos o cancélalos';
        }
        if ($motivos !== []) {
            return self::comprobacion('pagos', $etiqueta, EstadoComprobacion::Pendiente, ucfirst(implode('; ', $motivos)).'.');
        }

        return $confirmados->isEmpty()
            ? self::comprobacion('pagos', $etiqueta, EstadoComprobacion::NoAplica, 'Sin gastos que pagar.')
            : self::comprobacion('pagos', $etiqueta, EstadoComprobacion::Correcto, 'Todos los gastos confirmados están pagados ('.$registrados->count().' pago(s) registrado(s)).');
    }

    private function contratos(Collection $contratos): array
    {
        if ($contratos->isEmpty()) {
            return self::comprobacion('contratos', 'Contratos', EstadoComprobacion::NoAplica, 'La orden no tiene obligaciones contractuales vinculadas.');
        }

        return self::comprobacion('contratos', 'Contratos', EstadoComprobacion::Bloqueado,
            'Cierre financiero pendiente de resolución contractual. El estado administrativo y un saldo de pago en cero no acreditan por sí solos que toda obligación esté extinguida; D-05 debe definir la verificación formal.');
    }

    private function evidencias(Collection $confirmados, Collection $registrados, Collection $cGasto, Collection $cPago): array
    {
        $faltan = [
            ...$confirmados->reject(fn ($g) => (int) ($cGasto[$g->id] ?? 0) > 0)->pluck('codigo'),
            ...$registrados->reject(fn ($p) => (int) ($cPago[$p->id] ?? 0) > 0)->pluck('codigo'),
        ];
        if ($faltan !== []) {
            return self::comprobacion('evidencias', 'Evidencias', EstadoComprobacion::Bloqueado, 'Registros sin comprobante privado: '.implode(', ', $faltan).'.');
        }

        return $confirmados->isEmpty() && $registrados->isEmpty()
            ? self::comprobacion('evidencias', 'Evidencias', EstadoComprobacion::NoAplica, 'Sin gastos ni pagos que respaldar.')
            : self::comprobacion('evidencias', 'Evidencias', EstadoComprobacion::Correcto, 'Gastos y pagos conservan sus comprobantes privados.');
    }

    /** Hito técnico: orden en revisión con todo el cierre técnico cumplido (no incluye el requisito financiero: sin circularidad). */
    private function tecnico(Operacion $operacion): array
    {
        $etiqueta = 'Estado técnico';
        if ($operacion->estado === EstadoOperacion::Cancelada) {
            // D-24: la cancelación registrada sustituye la conclusión técnica. Lo que procede es el cierre de cancelación,
            // que nunca finaliza la orden; sin registros económicos el caso queda en D-25 (solo detección).
            return self::comprobacion('tecnico', $etiqueta, EstadoComprobacion::Correcto,
                'Orden cancelada: la cancelación registrada sustituye la conclusión técnica. Corresponde un cierre de cancelación (D-24), que no finaliza la orden.');
        }
        if ($operacion->estado !== EstadoOperacion::EnRevision) {
            return self::comprobacion('tecnico', $etiqueta, EstadoComprobacion::Pendiente,
                "La orden no ha concluido técnicamente: está «{$operacion->estado->etiqueta()}»; el hito exigido es la recepción conforme en revisión.");
        }
        $faltan = RequisitosOrden::incumplidos(app(RequisitosOrden::class)->cierreTecnico($operacion));
        if ($faltan !== []) {
            return self::comprobacion('tecnico', $etiqueta, EstadoComprobacion::Pendiente, 'Cierre técnico incompleto: '.$faltan[0]->detalle);
        }

        return self::comprobacion('tecnico', $etiqueta, EstadoComprobacion::Correcto, 'Recepción técnica conforme vigente y requisitos técnicos cumplidos.');
    }

    private static function comprobacion(string $clave, string $etiqueta, EstadoComprobacion $estado, string $detalle): array
    {
        return ['clave' => $clave, 'etiqueta' => $etiqueta, 'estado' => $estado, 'detalle' => $detalle];
    }
}
