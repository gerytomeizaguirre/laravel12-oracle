<?php

namespace App\Queries\Contabilidad;

use App\Enums\TipoMovimientoMaterial;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\HoraExtra;
use App\Models\Mantenimiento;
use App\Models\MovimientoMaterial;
use App\Models\MovimientoPresupuesto;
use App\Models\ProyectoInfraestructura;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Plan v4: única fuente del costo de operación. Devuelve «líneas de costo» con su fecha civil, concepto, contexto
 * (infraestructura, activo, tipo de activo, mantenimiento, proyecto, tarea), persona o empresa, horas e importe en
 * centavos. Todo lo demás (paneles, Contabilidad, comparación, matriz y reportes) agrega estas líneas.
 *
 * - Mano de obra interna: tramos de tiempo vigentes y cerrados × tarifa congelada (si el tramo es anterior a las
 *   tarifas, la tarifa actual de la persona, marcada como tal).
 * - Contratación externa: monto de las tareas de empresa externa (fecha: completada o, si no, prevista).
 * - Materiales: consumos menos devoluciones en mantenimientos y proyectos, al costo de cada movimiento. Cuentan como
 *   ejecución interna en el filtro de ejecución.
 * - Otros costos: gastos del presupuesto registrados a mano en un mantenimiento (los de tareas de empresa externa ya
 *   están en «Contratación externa»).
 * - Compras recibidas: gastos de órdenes de compra, aparte (lo comprado se cuenta al consumirse como material).
 *
 * El alcance se aplica siempre (AlcanceCostos): el Administrador ve todo; el Supervisor, sus infraestructuras y los
 * proyectos que supervisa; nadie más ve importes.
 */
class CostosOperacion
{
    /** @return Collection<int, array<string, mixed>> */
    public function lineas(User $actor, FiltrosCosto $f): Collection
    {
        $alcance = AlcanceCostos::infraestructuras($actor);
        if ($alcance === []) {
            return collect();
        }
        $lineas = collect()
            ->concat($this->manoDeObra($f))
            ->concat($this->contrataciones($f))
            ->concat($this->materiales($f))
            ->concat($this->otros($f))
            ->concat($this->compras($f));

        return $lineas->filter(fn (array $l) => $this->enAlcance($actor, $alcance, $l) && $this->cumple($f, $l))->values();
    }

    /**
     * Costo real acumulado de un proyecto (centavos), sin alcance de usuario: mano de obra, contratistas, materiales y
     * otros costos de sus tareas desde el inicio. Es el mismo costo del reporte Proyectos.
     */
    public function costoDeProyecto(int $proyectoId): int
    {
        $f = new FiltrosCosto(proyectoId: $proyectoId);

        return (int) collect()->concat($this->manoDeObra($f))->concat($this->contrataciones($f))->concat($this->materiales($f))->concat($this->otros($f))
            ->filter(fn (array $l) => $l['proyecto_id'] === $proyectoId && in_array($l['concepto'], FiltrosCosto::OPERATIVOS, true))->sum('centavos');
    }

    /**
     * Lo que un proyecto consume de su presupuesto al cerrarse (centavos): su costo real sin los materiales del
     * inventario, que ya se descontaron del presupuesto al comprarlos (no se cuentan dos veces).
     */
    public function consumoPresupuestarioDeProyecto(int $proyectoId): int
    {
        $f = new FiltrosCosto(proyectoId: $proyectoId);

        return (int) collect()->concat($this->manoDeObra($f))->concat($this->contrataciones($f))->concat($this->otros($f))
            ->filter(fn (array $l) => $l['proyecto_id'] === $proyectoId && in_array($l['concepto'], ['mano_obra', 'contratacion', 'otros'], true))->sum('centavos');
    }

    /**
     * Costo operativo (centavos) de cada mantenimiento indicado, con el alcance de costos del usuario: mano de obra,
     * contratistas, materiales y otros costos desde su inicio. Lo usan la lista, la ficha y el reporte de tickets.
     *
     * @param  list<int|string|null>  $mantenimientos
     * @return Collection<int, int> mantenimiento_id => centavos
     */
    public function costoPorMantenimiento(User $actor, array $mantenimientos): Collection
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($mantenimientos))));
        if ($ids === []) {
            return collect();
        }

        return $this->lineas($actor, new FiltrosCosto)
            ->filter(fn (array $l) => in_array((int) $l['mantenimiento_id'], $ids, true) && in_array($l['concepto'], FiltrosCosto::OPERATIVOS, true))
            ->groupBy(fn (array $l) => (int) $l['mantenimiento_id'])->map(fn (Collection $g) => (int) $g->sum('centavos'));
    }

    /** @param Collection<int, array<string, mixed>> $lineas @return array<string, int|float> totales por concepto, operativo y horas */
    public static function resumen(Collection $lineas): array
    {
        $r = array_fill_keys(array_keys(FiltrosCosto::CONCEPTOS), 0);
        foreach ($lineas as $l) {
            $r[$l['concepto']] += $l['centavos'];
        }
        $r['operativo'] = array_sum(array_intersect_key($r, array_flip(FiltrosCosto::OPERATIVOS)));
        $r['horas'] = round((float) $lineas->where('concepto', 'mano_obra')->sum('horas'), 2);
        $r['horas_extra'] = round((float) $lineas->where('concepto', 'mano_obra')->sum('horas_extra'), 2);
        $r['centavos_extra'] = (int) $lineas->where('concepto', 'mano_obra')->sum('centavos_extra');

        return $r;
    }

    /**
     * Serie por día, semana ISO o mes entre «desde» y «hasta» (incluye períodos sin costo, para el gráfico).
     *
     * @param  Collection<int, array<string, mixed>>  $lineas
     * @return list<array{clave: string, etiqueta: string, desde: string, hasta: string, conceptos: array<string, int>, operativo: int}>
     */
    public static function porPeriodo(Collection $lineas, string $agrupacion, string $desde, string $hasta): array
    {
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $desde, Zona::ZONA);
        $fin = CarbonImmutable::createFromFormat('!Y-m-d', $hasta, Zona::ZONA);
        $periodos = [];
        $cursor = match ($agrupacion) {
            'semana' => $inicio->startOfWeek(CarbonImmutable::MONDAY),
            'mes' => $inicio->startOfMonth(),
            default => $inicio,
        };
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        while ($cursor->lte($fin) && count($periodos) < 400) {
            [$clave, $hastaP, $etiqueta, $siguiente] = match ($agrupacion) {
                'semana' => [$cursor->format('o-\\WW'), $cursor->addDays(6), 'Sem '.$cursor->isoWeek().' ('.$cursor->format('d/m').')', $cursor->addWeek()],
                'mes' => [$cursor->format('Y-m'), $cursor->endOfMonth(), ucfirst($meses[$cursor->month - 1]).' '.$cursor->year, $cursor->addMonthNoOverflow()->startOfMonth()],
                default => [$cursor->toDateString(), $cursor, $cursor->format('d/m'), $cursor->addDay()],
            };
            $periodos[$clave] = ['clave' => $clave, 'etiqueta' => $etiqueta, 'desde' => $cursor->toDateString(), 'hasta' => $hastaP->toDateString(),
                'conceptos' => array_fill_keys(array_keys(FiltrosCosto::CONCEPTOS), 0), 'operativo' => 0];
            $cursor = $siguiente;
        }
        foreach ($lineas as $l) {
            $dia = CarbonImmutable::createFromFormat('!Y-m-d', $l['fecha'], Zona::ZONA);
            $clave = match ($agrupacion) {
                'semana' => $dia->startOfWeek(CarbonImmutable::MONDAY)->format('o-\\WW'),
                'mes' => $dia->format('Y-m'),
                default => $dia->toDateString(),
            };
            if (! isset($periodos[$clave])) {
                continue;
            }
            $periodos[$clave]['conceptos'][$l['concepto']] += $l['centavos'];
            if (in_array($l['concepto'], FiltrosCosto::OPERATIVOS, true)) {
                $periodos[$clave]['operativo'] += $l['centavos'];
            }
        }

        return array_values($periodos);
    }

    /**
     * Agrupa por una clave de la línea (infraestructura_id, activo_id, user_id, proveedor_id…) con totales por concepto.
     *
     * @param  Collection<int, array<string, mixed>>  $lineas
     * @return Collection<int|string, array{conceptos: array<string, int|float>, lineas: int}>
     */
    public static function agrupar(Collection $lineas, string $clave): Collection
    {
        return $lineas->filter(fn ($l) => $l[$clave] !== null)->groupBy($clave)
            ->map(fn (Collection $grupo) => ['conceptos' => self::resumen($grupo), 'lineas' => $grupo->count()])
            ->sortByDesc(fn ($g) => $g['conceptos']['operativo'] + $g['conceptos']['compras']);
    }

    /** Costo de un mantenimiento (sin período): sus horas, contrataciones, materiales y otros costos. */
    public function deMantenimiento(User $actor, Mantenimiento $mantenimiento): Collection
    {
        return $this->lineas($actor, new FiltrosCosto(mantenimientoId: $mantenimiento->id));
    }

    public function deTarea(User $actor, TareaTrabajo $tarea): Collection
    {
        return $this->lineas($actor, new FiltrosCosto(tareaId: $tarea->id));
    }

    public function deProyecto(User $actor, ProyectoInfraestructura $proyecto, ?FiltrosCosto $f = null): Collection
    {
        return $this->lineas($actor, ($f ?? new FiltrosCosto)->con(['proyectoId' => $proyecto->id]));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Fuentes
    // ---------------------------------------------------------------------------------------------------------------

    private function manoDeObra(FiltrosCosto $f): Collection
    {
        [$desde, $hasta] = $f->limitesUtc();
        $consulta = RegistroTiempo::query()->vigentes()->whereNotNull('registros_tiempo.fin')
            ->with(['usuario:id,name,rol,tarifa_hora', 'mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'activo_id', 'tipo'),
                'mantenimiento.activo:id,infraestructura_id,tipo_activo_id',
                'tarea' => fn ($q) => $q->withTrashed()->select('id', 'mantenimiento_id', 'proyecto_infraestructura_id', 'ejecutor', 'contratista_id'),
                'tarea.proyectoInfraestructura:id,infraestructura_id,supervisor_id'])
            ->when($desde, fn ($q) => $q->where('registros_tiempo.inicio', '>=', $desde))
            ->when($hasta, fn ($q) => $q->where('registros_tiempo.inicio', '<', $hasta))
            ->when($f->personaId, fn ($q, $v) => $q->where('registros_tiempo.user_id', $v))
            ->when($f->tareaId, fn ($q, $v) => $q->where('registros_tiempo.tarea_trabajo_id', $v))
            ->when($f->mantenimientoId, fn ($q, $v) => $q->where('registros_tiempo.mantenimiento_id', $v));
        if ($f->proyectoId) {
            $consulta->whereIn('registros_tiempo.tarea_trabajo_id', TareaTrabajo::withTrashed()->where('proyecto_infraestructura_id', $f->proyectoId)->select('id'));
        }

        $registros = $consulta->get();
        $extra = $this->minutosExtra($registros);

        return $registros->map(function (RegistroTiempo $r) use ($extra) {
            $tarifa = $r->tarifa_hora ?? $r->usuario?->tarifa_hora;
            $minutos = $r->minutos();
            $contexto = $this->contexto($r->mantenimiento, $r->tarea);
            // C-8: los minutos extra aprobados del día (asignados en orden cronológico) llevan el recargo.
            $minExtra = min($minutos, $extra[$r->id] ?? 0);
            $centavosHora = $tarifa === null ? 0 : Importe::centavos($tarifa);

            return $contexto + [
                'fecha' => CarbonImmutable::parse($r->inicio, 'UTC')->setTimezone(Zona::ZONA)->toDateString(),
                'concepto' => 'mano_obra', 'user_id' => (int) $r->user_id, 'proveedor_id' => null,
                'horas' => round($minutos / 60, 2), 'tarifa' => $tarifa === null ? null : (string) $tarifa,
                'tarifa_actual' => $r->tarifa_hora === null && $tarifa !== null,
                'centavos' => (int) round((($minutos - $minExtra) + $minExtra * Jornada::factorExtra()) * $centavosHora / 60),
                'horas_extra' => round($minExtra / 60, 2),
                'centavos_extra' => (int) round($minExtra * Jornada::factorExtra() * $centavosHora / 60),
                'ejecucion' => 'interna', 'referencia' => 'Tiempo #'.$r->id,
            ];
        });
    }

    /**
     * C-8: minutos extra aprobados por tramo. El reparto de cada día usa todos los tramos de la persona en ese día
     * (aunque un filtro muestre solo algunos), para que el orden cronológico sea el real.
     *
     * @param  Collection<int, RegistroTiempo>  $registros
     * @return array<int, int> registro_id => minutos extra con recargo
     */
    private function minutosExtra(Collection $registros): array
    {
        if ($registros->isEmpty()) {
            return [];
        }
        $dias = $registros->map(fn (RegistroTiempo $r) => $r->user_id.'|'.Jornada::dia($r))->unique();
        $aprobados = HoraExtra::query()->where('estado', HoraExtra::APROBADA)->whereIn('user_id', $registros->pluck('user_id')->unique())
            ->get(['user_id', 'fecha'])->map(fn ($h) => $h->user_id.'|'.$h->fecha->toDateString())->flip();
        $reparto = [];
        foreach ($dias as $clave) {
            if (! isset($aprobados[$clave])) {
                continue;
            }
            [$usuario, $fecha] = explode('|', $clave);
            $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $fecha, Zona::ZONA)->utc();
            $tramos = RegistroTiempo::query()->vigentes()->whereNotNull('fin')->where('user_id', (int) $usuario)
                ->where('inicio', '>=', $inicio)->where('inicio', '<', $inicio->addDay())->get();
            $reparto += Jornada::repartoExtra($tramos);
        }

        return $reparto;
    }

    private function contrataciones(FiltrosCosto $f): Collection
    {
        $consulta = TareaTrabajo::query()->where('ejecutor', 'contratista')->whereNotNull('costo_contratacion')
            ->with(['mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'activo_id', 'tipo'), 'mantenimiento.activo:id,infraestructura_id,tipo_activo_id',
                'proyectoInfraestructura:id,infraestructura_id,supervisor_id'])
            ->when($f->tareaId, fn ($q, $v) => $q->whereKey($v))
            ->when($f->mantenimientoId, fn ($q, $v) => $q->where('mantenimiento_id', $v))
            ->when($f->proyectoId, fn ($q, $v) => $q->where('proyecto_infraestructura_id', $v))
            ->when($f->empresaId, fn ($q, $v) => $q->where('contratista_id', $v));

        return $consulta->get()->map(function (TareaTrabajo $t) {
            $fecha = $t->completada_at !== null
                ? CarbonImmutable::parse($t->completada_at, 'UTC')->setTimezone(Zona::ZONA)->toDateString() : $t->fecha_prevista->toDateString();

            return $this->contexto($t->mantenimiento, $t) + [
                'fecha' => $fecha, 'concepto' => 'contratacion', 'user_id' => null, 'proveedor_id' => (int) $t->contratista_id,
                'horas' => null, 'tarifa' => null, 'tarifa_actual' => false, 'horas_extra' => 0, 'centavos_extra' => 0, 'centavos' => Importe::centavos($t->costo_contratacion),
                'ejecucion' => 'externa', 'referencia' => $t->descripcion,
            ];
        })->filter(fn ($l) => $this->enFechas($f, $l['fecha']));
    }

    private function materiales(FiltrosCosto $f): Collection
    {
        if ($f->tareaId) {
            return collect(); // los materiales se registran por mantenimiento o proyecto, no por tarea
        }
        [$desde, $hasta] = $f->limitesUtc();
        $consulta = MovimientoMaterial::query()->whereIn('tipo', [TipoMovimientoMaterial::Consumo->value, TipoMovimientoMaterial::Devolucion->value])
            ->where(fn ($q) => $q->whereNotNull('mantenimiento_id')->orWhereNotNull('proyecto_infraestructura_id'))
            ->with(['mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'activo_id', 'tipo'), 'mantenimiento.activo:id,infraestructura_id,tipo_activo_id',
                'proyecto:id,infraestructura_id,supervisor_id', 'material:id,codigo,nombre'])
            ->when($desde, fn ($q) => $q->where('created_at', '>=', $desde))
            ->when($hasta, fn ($q) => $q->where('created_at', '<', $hasta))
            ->when($f->mantenimientoId, fn ($q, $v) => $q->where('mantenimiento_id', $v))
            ->when($f->proyectoId, fn ($q, $v) => $q->where('proyecto_infraestructura_id', $v));

        return $consulta->get()->map(function (MovimientoMaterial $m) {
            $importe = Importe::centavos($m->importe() ?? 0);

            return $this->contexto($m->mantenimiento, null, $m->proyecto) + [
                'fecha' => CarbonImmutable::parse($m->created_at, 'UTC')->setTimezone(Zona::ZONA)->toDateString(),
                'concepto' => 'materiales', 'user_id' => null, 'proveedor_id' => null, 'horas' => null, 'tarifa' => null, 'tarifa_actual' => false, 'horas_extra' => 0, 'centavos_extra' => 0,
                'centavos' => $m->tipo === TipoMovimientoMaterial::Devolucion ? -$importe : $importe,
                'ejecucion' => 'interna', 'referencia' => $m->material?->codigo, // los materiales cuentan como gasto interno
            ];
        });
    }

    private function otros(FiltrosCosto $f): Collection
    {
        if ($f->tareaId || $f->proyectoId) {
            return collect();
        }
        // Sin los gastos generados por tareas de empresa externa: ya se cuentan como «Contratación externa».
        $consulta = MovimientoPresupuesto::query()->where('tipo', TipoMovimientoPresupuesto::Gasto->value)->whereNotNull('mantenimiento_id')
            ->whereNull('orden_compra_id')->whereNull('tarea_trabajo_id')
            ->with(['mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'activo_id', 'tipo'), 'mantenimiento.activo:id,infraestructura_id,tipo_activo_id'])
            ->when($f->desde, fn ($q, $v) => $q->whereDate('fecha', '>=', $v))
            ->when($f->hasta, fn ($q, $v) => $q->whereDate('fecha', '<=', $v))
            ->when($f->mantenimientoId, fn ($q, $v) => $q->where('mantenimiento_id', $v));

        return $consulta->get()->map(fn (MovimientoPresupuesto $m) => $this->contexto($m->mantenimiento, null) + [
            'fecha' => $m->fecha->toDateString(), 'concepto' => 'otros', 'user_id' => null, 'proveedor_id' => null,
            'horas' => null, 'tarifa' => null, 'tarifa_actual' => false, 'horas_extra' => 0, 'centavos_extra' => 0, 'centavos' => Importe::centavos($m->monto),
            'ejecucion' => null, 'referencia' => $m->referencia,
        ]);
    }

    private function compras(FiltrosCosto $f): Collection
    {
        if ($f->tareaId || $f->proyectoId || $f->mantenimientoId || $f->activoId || $f->tipoActivoId || $f->personaId) {
            return collect();
        }
        $consulta = MovimientoPresupuesto::query()->where('tipo', TipoMovimientoPresupuesto::Gasto->value)->whereNotNull('orden_compra_id')
            ->with('ordenCompra:id,codigo,proveedor_id')
            ->when($f->desde, fn ($q, $v) => $q->whereDate('fecha', '>=', $v))
            ->when($f->hasta, fn ($q, $v) => $q->whereDate('fecha', '<=', $v));

        return $consulta->get()->map(fn (MovimientoPresupuesto $m) => [
            'infraestructura_id' => $m->infraestructura_id === null ? null : (int) $m->infraestructura_id, 'activo_id' => null, 'tipo_activo_id' => null,
            'mantenimiento_id' => null, 'tipo_mantenimiento' => null, 'proyecto_id' => null, 'supervisor_proyecto_id' => null, 'tarea_id' => null,
            'fecha' => $m->fecha->toDateString(), 'concepto' => 'compras', 'user_id' => null,
            'proveedor_id' => $m->ordenCompra?->proveedor_id === null ? null : (int) $m->ordenCompra->proveedor_id,
            'horas' => null, 'tarifa' => null, 'tarifa_actual' => false, 'horas_extra' => 0, 'centavos_extra' => 0, 'centavos' => Importe::centavos($m->monto),
            'ejecucion' => null, 'referencia' => $m->ordenCompra?->codigo ?? $m->referencia,
        ]);
    }

    /** Contexto de una línea: infraestructura, activo, tipo de activo, mantenimiento o proyecto y tarea. @return array<string, mixed> */
    private function contexto(?Mantenimiento $mantenimiento, ?TareaTrabajo $tarea, ?ProyectoInfraestructura $proyecto = null): array
    {
        $proyecto ??= $tarea?->proyecto_infraestructura_id !== null ? $tarea->proyectoInfraestructura : null;
        $activo = $mantenimiento?->activo;

        return [
            'infraestructura_id' => $activo?->infraestructura_id !== null ? (int) $activo->infraestructura_id
                : ($proyecto?->infraestructura_id !== null ? (int) $proyecto->infraestructura_id : null),
            'activo_id' => $activo ? (int) $activo->id : null,
            'tipo_activo_id' => $activo?->tipo_activo_id !== null ? (int) $activo->tipo_activo_id : null,
            'mantenimiento_id' => $mantenimiento ? (int) $mantenimiento->id : null,
            'tipo_mantenimiento' => $mantenimiento?->tipo?->value,
            'proyecto_id' => $proyecto ? (int) $proyecto->id : null,
            'supervisor_proyecto_id' => $proyecto ? (int) $proyecto->supervisor_id : null,
            'tarea_id' => $tarea ? (int) $tarea->id : null,
        ];
    }

    /** @param list<int>|null $alcance */
    private function enAlcance(User $actor, ?array $alcance, array $l): bool
    {
        if ($alcance === null) {
            return true;
        }

        return ($l['infraestructura_id'] !== null && in_array($l['infraestructura_id'], $alcance, true))
            || ($l['proyecto_id'] !== null && $l['supervisor_proyecto_id'] === $actor->id);
    }

    private function cumple(FiltrosCosto $f, array $l): bool
    {
        return (! $f->infraestructuraId || $l['infraestructura_id'] === $f->infraestructuraId)
            && (! $f->activoId || $l['activo_id'] === $f->activoId)
            && (! $f->tipoActivoId || $l['tipo_activo_id'] === $f->tipoActivoId)
            && (! $f->tipoMantenimiento || $l['tipo_mantenimiento'] === $f->tipoMantenimiento)
            && (! $f->ejecucion || $l['ejecucion'] === $f->ejecucion)
            && (! $f->personaId || $l['user_id'] === $f->personaId)
            && (! $f->empresaId || $l['proveedor_id'] === $f->empresaId)
            && (! $f->proyectoId || $l['proyecto_id'] === $f->proyectoId)
            && $this->enFechas($f, $l['fecha']);
    }

    private function enFechas(FiltrosCosto $f, string $fecha): bool
    {
        return (! $f->desde || $fecha >= $f->desde) && (! $f->hasta || $fecha <= $f->hasta);
    }

    /** Consulta base de tramos de tiempo sin filtros (para Sueldos, que agrupa por persona aunque no tenga tarifa). */
    public static function tramosVigentes(): Builder
    {
        return RegistroTiempo::query()->vigentes()->whereNotNull('registros_tiempo.fin');
    }
}
