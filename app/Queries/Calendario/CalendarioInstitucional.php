<?php

namespace App\Queries\Calendario;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\GarantiaContrato;
use App\Models\HitoProyecto;
use App\Models\Mantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proyecto;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Tarea;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * M11.2: calendario institucional de solo lectura. Reúne fechas reales ya registradas en los módulos, siempre a partir
 * de consultas limitadas por los scopes visiblePara (mismo criterio que las Policies view), antes de construir eventos.
 *
 * - Fechas civiles (Y-m-d) de órdenes, actividades, tareas, ocurrencias, hitos, entregables, contratos y garantías:
 *   eventos de día completo, sin conversión de zona (no se desplazan).
 * - Reservas: intervalos [inicio, fin) guardados en UTC y presentados en Operacion::ZONA; el fin es exclusivo.
 * - Preventivo M6: ocurrencias reales con su estado; las órdenes ya generadas se muestran como orden «preventivo»
 *   (sin repetir la ocurrencia). Las fechas futuras sin ocurrencia se calculan con CalendarioPreventivo y se marcan
 *   «Previsto»: no se crea nada al consultar.
 * - Sin fuente de vencimiento real (no se muestran ni se inventan): tickets (sin SLA ni fecha límite), solicitudes de
 *   autorización y de cierre financiero (solo fecha de creación), gastos y pagos (registros económicos, no plazos).
 *   Los proyectos no tienen fechas propias: usan las de su orden central, que ya aparece como orden.
 *
 * Rango: días civiles [desde, hasta], ambos incluidos, como máximo MAX_DIAS. Las consultas usan solapamiento.
 */
class CalendarioInstitucional
{
    public const MAX_DIAS = 62;

    /** Límite de fechas previstas por plan dentro del rango (protege frente a periodicidades diarias). */
    public const MAX_PREVISTAS_POR_PLAN = 62;

    public const CATEGORIAS = [
        'operacion' => 'Órdenes de trabajo',
        'correctivo' => 'Mantenimiento correctivo',
        'preventivo' => 'Mantenimiento preventivo',
        'actividad' => 'Actividades',
        'tarea' => 'Tareas',
        'proyecto' => 'Hitos y entregables',
        'contrato' => 'Contratos y garantías',
        'reserva' => 'Reservas de recursos',
    ];

    /** Categorías con un único enum de estado: solo en ellas el filtro de estado tiene significado. */
    public const ESTADOS_FILTRABLES = [
        'operacion' => EstadoOperacion::class,
        'actividad' => EstadoActividad::class,
        'reserva' => EstadoReserva::class,
    ];

    public function __construct(private CalendarioPreventivo $preventivo) {}

    /**
     * @param  list<string>  $categorias  vacías = todas
     * @return list<array<string, mixed>> eventos ordenados por inicio
     */
    public function consultar(User $actor, CarbonImmutable $desde, CarbonImmutable $hasta, array $categorias = [],
        ?int $areaId = null, ?int $procesoId = null, ?string $estado = null): array
    {
        $desde = $desde->startOfDay();
        $hasta = $hasta->startOfDay();
        if ($hasta->lt($desde) || $desde->diffInDays($hasta) + 1 > self::MAX_DIAS) {
            throw new \InvalidArgumentException('Rango de calendario no válido.');
        }
        $quiere = fn (string $c) => $categorias === [] || in_array($c, $categorias, true);
        $d = $desde->toDateString();
        $h = $hasta->toDateString();
        $filtro = ['area' => $areaId, 'proceso' => $procesoId, 'estado' => $estado];

        $eventos = [];
        if ($quiere('operacion') || $quiere('correctivo') || $quiere('preventivo')) {
            array_push($eventos, ...$this->operaciones($actor, $d, $h, $filtro, $quiere));
        }
        if ($quiere('actividad')) {
            array_push($eventos, ...$this->actividades($actor, $d, $h, $filtro));
        }
        if ($quiere('tarea')) {
            array_push($eventos, ...$this->tareas($actor, $d, $h, $filtro));
            array_push($eventos, ...$this->tareasTrabajo($actor, $d, $h, $filtro));
        }
        if ($quiere('preventivo') || $quiere('correctivo')) {
            array_push($eventos, ...$this->mantenimientos($actor, $d, $h, $filtro, $quiere));
        }
        if ($quiere('preventivo')) {
            array_push($eventos, ...$this->preventivos($actor, $d, $h, $filtro));
        }
        if ($quiere('proyecto')) {
            array_push($eventos, ...$this->cronograma($actor, $d, $h, $filtro));
        }
        if ($quiere('contrato')) {
            array_push($eventos, ...$this->contratos($actor, $d, $h, $filtro));
        }
        if ($quiere('reserva')) {
            array_push($eventos, ...$this->reservas($actor, $desde, $hasta, $filtro));
        }

        usort($eventos, fn (array $a, array $b) => [$a['dia_inicio'], $a['todo_el_dia'] ? 0 : 1, $a['inicio'], $a['id']]
            <=> [$b['dia_inicio'], $b['todo_el_dia'] ? 0 : 1, $b['inicio'], $b['id']]);

        return $eventos;
    }

    /** Órdenes con ámbito de área/proceso aplicado (base de actividades, tareas y cronograma). */
    private function ordenes(User $actor, array $filtro): Builder
    {
        return Operacion::query()->visiblePara($actor)
            ->when($filtro['area'], fn (Builder $q, int $a) => $q->where('operaciones.area_id', $a))
            ->when($filtro['proceso'], fn (Builder $q, int $p) => $q->where('operaciones.proceso_id', $p));
    }

    /** Condición de solapamiento de dos fechas civiles (punto) con [d, h]: alguna cae dentro. */
    private static function algunaEnRango(Builder $q, array $columnas, string $d, string $h): void
    {
        $q->where(function (Builder $w) use ($columnas, $d, $h) {
            foreach ($columnas as $columna) {
                $w->orWhereBetween($columna, [$d, $h]);
            }
        });
    }

    private function operaciones(User $actor, string $d, string $h, array $filtro, \Closure $quiere): array
    {
        if (! $actor->can('viewAny', Operacion::class)) {
            return [];
        }
        $consulta = $this->ordenes($actor, $filtro)
            ->when($filtro['estado'] && $quiere('operacion'), fn (Builder $q) => $q->where('operaciones.estado', $filtro['estado']))
            ->withExists(['ordenCorrectiva', 'ocurrenciaPreventiva'])
            ->tap(fn (Builder $q) => self::algunaEnRango($q, ['fecha_inicio', 'fecha_limite'], $d, $h))
            ->orderBy('id')
            ->get(['id', 'codigo', 'nombre', 'estado', 'fecha_inicio', 'fecha_limite', 'area_id', 'proceso_id']);

        $eventos = [];
        foreach ($consulta as $orden) {
            $categoria = $orden->orden_correctiva_exists ? 'correctivo' : ($orden->ocurrencia_preventiva_exists ? 'preventivo' : 'operacion');
            if (! $quiere($categoria)) {
                continue;
            }
            foreach (['fecha_inicio' => ['inicio', 'Inicio'], 'fecha_limite' => ['limite', 'Fecha límite']] as $columna => [$tipo, $texto]) {
                $fecha = self::civil($orden->getRawOriginal($columna));
                if ($fecha < $d || $fecha > $h) {
                    continue;
                }
                $eventos[] = self::evento('operacion', $orden->id, $tipo, $fecha, null, "{$orden->codigo} · {$orden->nombre}",
                    $orden->estado->etiqueta(), $categoria, route('operaciones.show', $orden->id), $texto);
            }
        }

        return $eventos;
    }

    private function actividades(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', Actividad::class)) {
            return [];
        }
        $consulta = $this->actividadesVisibles($actor, $filtro)
            ->tap(fn (Builder $q) => self::algunaEnRango($q, ['fecha_inicio', 'fecha_limite'], $d, $h))
            ->with('operacion:id,codigo')
            ->orderBy('id');
        if ($filtro['estado'] && EstadoActividad::tryFrom($filtro['estado'])) {
            $consulta->where('estado', $filtro['estado']);
        }

        $eventos = [];
        foreach ($consulta->get(['id', 'codigo', 'nombre', 'estado', 'fecha_inicio', 'fecha_limite', 'operacion_id']) as $actividad) {
            foreach (['fecha_inicio' => ['inicio', 'Inicio'], 'fecha_limite' => ['limite', 'Fecha límite']] as $columna => [$tipo, $texto]) {
                $fecha = self::civil($actividad->getRawOriginal($columna));
                if ($fecha < $d || $fecha > $h) {
                    continue;
                }
                $eventos[] = self::evento('actividad', $actividad->id, $tipo, $fecha, null, "{$actividad->codigo} · {$actividad->nombre}",
                    $actividad->estado->etiqueta(), 'actividad', route('actividades.show', $actividad->id),
                    $texto.' · Orden '.$actividad->operacion->codigo);
            }
        }

        return $eventos;
    }

    private function tareas(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', Actividad::class)) {
            return [];
        }
        $actividades = $this->actividadesVisibles($actor, $filtro)->select('actividades.id');
        $tareas = Tarea::query()->whereIn('actividad_id', $actividades)->whereBetween('fecha_limite', [$d, $h])
            ->with('actividad:id,codigo')->orderBy('id')->get(['id', 'titulo', 'estado', 'fecha_limite', 'actividad_id']);

        return $tareas->map(fn (Tarea $tarea) => self::evento('tarea', $tarea->id, 'limite', self::civil($tarea->getRawOriginal('fecha_limite')), null,
            $tarea->titulo, $tarea->estado->etiqueta(), 'tarea', route('actividades.show', $tarea->actividad_id),
            'Fecha límite · Actividad '.$tarea->actividad->codigo))->all();
    }

    /** Actividades visibles (scope por rol) acotadas por el área/proceso de su orden cuando se filtra. */
    private function actividadesVisibles(User $actor, array $filtro): Builder
    {
        return Actividad::query()->visiblePara($actor)->when($filtro['area'] || $filtro['proceso'], fn (Builder $q) => $q
            ->whereIn('operacion_id', Operacion::query()->select('operaciones.id')
                ->when($filtro['area'], fn (Builder $o, int $a) => $o->where('area_id', $a))
                ->when($filtro['proceso'], fn (Builder $o, int $p) => $o->where('proceso_id', $p))));
    }

    /**
     * Mantenimientos de activos (infraestructura crítica): cada fecha programada según su periodicidad dentro del rango
     * (calculada al consultar; no se crea nada). Los correctivos tienen una sola fecha. Los eliminados no aparecen.
     */
    private function mantenimientos(User $actor, string $d, string $h, array $filtro, \Closure $quiere): array
    {
        if (! $actor->can('viewAny', Mantenimiento::class)) {
            return [];
        }
        $consulta = Mantenimiento::query()->visiblePara($actor)
            ->whereDate('fecha_programada', '<=', $h)
            ->where(fn (Builder $q) => $q->whereNull('fecha_fin_programacion')->orWhereDate('fecha_fin_programacion', '>=', $d))
            ->when($filtro['proceso'], fn (Builder $q, int $p) => $q->whereHas('activo', fn (Builder $a) => $a->where('proceso_id', $p)))
            ->when($filtro['area'], fn (Builder $q, int $a) => $q->whereHas('activo.proceso', fn (Builder $p) => $p->where('area_id', $a)))
            ->with('activo:id,codigo')->orderBy('id')
            ->get(['id', 'codigo', 'nombre', 'tipo', 'estado', 'periodicidad', 'fecha_programada', 'fecha_fin_programacion', 'activo_id']);
        $desde = CarbonImmutable::createFromFormat('!Y-m-d', $d, Operacion::ZONA);
        $hasta = CarbonImmutable::createFromFormat('!Y-m-d', $h, Operacion::ZONA);
        $eventos = [];
        foreach ($consulta as $m) {
            $categoria = $m->tipo->value === 'correctivo' ? 'correctivo' : 'preventivo';
            if (! $quiere($categoria)) {
                continue;
            }
            $inicio = CarbonImmutable::createFromFormat('!Y-m-d', self::civil($m->getRawOriginal('fecha_programada')), Operacion::ZONA);
            $fin = $m->fecha_fin_programacion
                ? CarbonImmutable::createFromFormat('!Y-m-d', self::civil($m->getRawOriginal('fecha_fin_programacion')), Operacion::ZONA)->min($hasta)
                : $hasta;
            foreach ($m->periodicidad->fechas($inicio, $fin, 400) as $fecha) {
                if ($fecha->lt($desde)) {
                    continue;
                }
                $eventos[] = self::evento('mantenimiento', $m->id, 'programada', $fecha->toDateString(), null,
                    "{$m->codigo} · {$m->nombre}", $m->estado->etiqueta(), $categoria, route('mantenimientos.show', $m->id),
                    'Fecha programada · Activo '.($m->activo?->codigo ?? '').' · '.$m->periodicidad->etiqueta());
            }
        }

        return $eventos;
    }

    /** Tareas de mantenimientos y de obras de proyecto, por su fecha prevista. */
    private function tareasTrabajo(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', TareaTrabajo::class)) {
            return [];
        }
        $porActivo = fn (Builder $a) => $a
            ->when($filtro['proceso'], fn (Builder $q, int $p) => $q->where('proceso_id', $p))
            ->when($filtro['area'], fn (Builder $q, int $ar) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $ar)));
        $tareas = TareaTrabajo::query()->visiblePara($actor)->whereBetween('fecha_prevista', [$d, $h])
            ->when($filtro['area'] || $filtro['proceso'], fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereHas('mantenimiento.activo', $porActivo)
                ->orWhereHas('proyecto', fn (Builder $p) => $p->whereIn('operacion_id', Operacion::query()->select('operaciones.id')
                    ->when($filtro['area'], fn (Builder $o, int $a) => $o->where('area_id', $a))
                    ->when($filtro['proceso'], fn (Builder $o, int $pr) => $o->where('proceso_id', $pr))))))
            ->with(['mantenimiento:id,codigo', 'proyecto:id,codigo'])->orderBy('id')
            ->get(['id', 'descripcion', 'estado', 'fecha_prevista', 'mantenimiento_id', 'proyecto_id']);

        return $tareas->map(fn (TareaTrabajo $t) => self::evento('tarea-trabajo', $t->id, 'prevista', self::civil($t->getRawOriginal('fecha_prevista')), null,
            $t->descripcion, $t->estado->etiqueta(), 'tarea',
            $t->mantenimiento_id ? route('mantenimientos.show', $t->mantenimiento_id) : route('obra-proyecto.show', $t->proyecto_id),
            'Fecha prevista · '.$t->contexto()))->all();
    }

    private function preventivos(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', PlanMantenimiento::class)) {
            return [];
        }
        $planes = PlanMantenimiento::query()->visiblePara($actor)
            ->when($filtro['proceso'], fn (Builder $q, int $p) => $q->where('proceso_id', $p))
            ->when($filtro['area'], fn (Builder $q, int $a) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $a)));

        // Ocurrencias reales sin orden generada (las generadas se muestran como su orden, sin duplicar).
        $ocurrencias = OcurrenciaMantenimiento::query()
            ->whereIn('plan_mantenimiento_id', (clone $planes)->select('planes_mantenimiento.id'))
            ->whereBetween('fecha_programada', [$d, $h])
            ->with('plan:id,codigo,nombre')->orderBy('id')
            ->get(['id', 'plan_mantenimiento_id', 'fecha_programada', 'estado', 'operacion_id']);

        $eventos = [];
        foreach ($ocurrencias as $ocurrencia) {
            if ($ocurrencia->estado === EstadoOcurrencia::Generada && $ocurrencia->operacion_id !== null) {
                continue;
            }
            $eventos[] = self::evento('ocurrencia', $ocurrencia->id, 'programada', self::civil($ocurrencia->getRawOriginal('fecha_programada')), null,
                "{$ocurrencia->plan->codigo} · {$ocurrencia->plan->nombre}", $ocurrencia->estado->etiqueta(), 'preventivo',
                route('planes.show', $ocurrencia->plan_mantenimiento_id), 'Fecha programada del plan');
        }

        foreach ($this->fechasPrevistas($planes, $d, $h) as ['plan' => $plan, 'dia' => $dia]) {
            $eventos[] = self::evento('previsto', $plan->id, 'prevista', $dia, null, "{$plan->codigo} · {$plan->nombre}", 'Previsto',
                'preventivo', route('planes.show', $plan->id), 'Fecha prevista según la periodicidad (no generada)', true);
        }

        return $eventos;
    }

    /**
     * Fechas previstas (calculadas, no generadas) de los planes indicados, ya acotados al alcance del usuario. Solo planes
     * activos con periodicidad programable, desde hoy, sin ocurrencia registrada y como máximo MAX_PREVISTAS_POR_PLAN por
     * plan. Compartido por el calendario (M11.2) y el reporte de mantenimiento (M11.3) para no duplicar la regla.
     *
     * @return list<array{plan: PlanMantenimiento, dia: string}>
     */
    public function fechasPrevistas(Builder $planes, string $d, string $h): array
    {
        $hoy = Operacion::hoy();
        if ($h < $hoy) {
            return [];
        }
        $existentes = OcurrenciaMantenimiento::query()
            ->whereIn('plan_mantenimiento_id', (clone $planes)->select('planes_mantenimiento.id'))
            ->where('fecha_programada', '>=', max($d, $hoy))->where('fecha_programada', '<=', $h)
            ->get(['plan_mantenimiento_id', 'fecha_programada'])
            ->map(fn ($o) => $o->plan_mantenimiento_id.'|'.self::civil($o->getRawOriginal('fecha_programada')))->flip();
        $base = CarbonImmutable::createFromFormat('!Y-m-d', max($d, $hoy), Operacion::ZONA);
        $previstas = [];
        foreach ((clone $planes)->where('activo', true)->orderBy('id')->get() as $plan) {
            if ($this->preventivo->impedimento($plan) !== null) {
                continue;
            }
            $fecha = $this->preventivo->siguienteDespuesDe($plan, $base->subDay());
            for ($i = 0; $fecha !== null && $fecha->toDateString() <= $h && $i < self::MAX_PREVISTAS_POR_PLAN; $i++) {
                $dia = $fecha->toDateString();
                $proxima = $plan->proxima_fecha?->format('Y-m-d');
                // No se prevén fechas anteriores a la próxima pendiente del plan (ya resueltas o en curso).
                if (($proxima === null || $dia >= $proxima) && ! isset($existentes[$plan->id.'|'.$dia])) {
                    $previstas[] = ['plan' => $plan, 'dia' => $dia];
                }
                $fecha = $this->preventivo->siguienteDespuesDe($plan, $fecha);
            }
        }

        return $previstas;
    }

    private function cronograma(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', Proyecto::class)) {
            return [];
        }
        $proyectos = Proyecto::query()->visiblePara($actor)->whereIn('operacion_id', $this->ordenes($actor, $filtro)->select('operaciones.id'))
            ->select('proyectos.id');
        $eventos = [];

        $hitos = HitoProyecto::query()->whereIn('proyecto_id', $proyectos)
            ->tap(fn (Builder $q) => self::algunaEnRango($q, ['fecha_inicio', 'fecha_fin'], $d, $h))
            ->with('proyecto:id,codigo')->orderBy('id')->get(['id', 'proyecto_id', 'codigo', 'nombre', 'estado', 'fecha_inicio', 'fecha_fin']);
        foreach ($hitos as $hito) {
            foreach (['fecha_inicio' => ['inicio', 'Inicio del hito'], 'fecha_fin' => ['fin', 'Fin del hito']] as $columna => [$tipo, $texto]) {
                $fecha = self::civil($hito->getRawOriginal($columna));
                if ($fecha >= $d && $fecha <= $h) {
                    $eventos[] = self::evento('hito', $hito->id, $tipo, $fecha, null, "{$hito->codigo} · {$hito->nombre}", $hito->estado->etiqueta(),
                        'proyecto', route('proyectos.hitos.show', [$hito->proyecto_id, $hito->id]), $texto.' · Proyecto '.$hito->proyecto->codigo);
                }
            }
        }

        $entregables = EntregableProyecto::query()->whereIn('proyecto_id', $proyectos)->whereBetween('fecha_comprometida', [$d, $h])
            ->with('proyecto')->orderBy('id')->get();
        $operador = $actor->rolDefinido() === Rol::Operador;
        foreach ($entregables as $entregable) {
            // El Operador solo consulta los entregables en los que participa (EntregableProyectoPolicy::view).
            if ($operador && ! Gate::forUser($actor)->allows('view', $entregable)) {
                continue;
            }
            $eventos[] = self::evento('entregable', $entregable->id, 'comprometida', self::civil($entregable->getRawOriginal('fecha_comprometida')), null,
                "{$entregable->codigo} · {$entregable->nombre}", $entregable->estado->etiqueta(), 'proyecto',
                route('proyectos.entregables.show', [$entregable->proyecto_id, $entregable->id]), 'Fecha comprometida · Proyecto '.$entregable->proyecto->codigo);
        }

        return $eventos;
    }

    private function contratos(User $actor, string $d, string $h, array $filtro): array
    {
        if (! $actor->can('viewAny', Contrato::class) || ! $actor->can('viewAny', Proyecto::class)) {
            return [];
        }
        $proyectos = Proyecto::query()->visiblePara($actor)->whereIn('operacion_id', $this->ordenes($actor, $filtro)->select('operaciones.id'))
            ->select('proyectos.id');
        $eventos = [];
        $contratos = Contrato::query()->whereIn('proyecto_id', $proyectos)
            ->tap(fn (Builder $q) => self::algunaEnRango($q, ['fecha_inicio', 'fecha_vencimiento'], $d, $h))
            ->orderBy('id')->get(['id', 'codigo', 'referencia', 'estado', 'fecha_inicio', 'fecha_vencimiento']);
        foreach ($contratos as $contrato) {
            foreach (['fecha_inicio' => ['inicio', 'Inicio del contrato'], 'fecha_vencimiento' => ['vencimiento', 'Vencimiento del contrato']] as $columna => [$tipo, $texto]) {
                $fecha = self::civil($contrato->getRawOriginal($columna));
                if ($fecha >= $d && $fecha <= $h) {
                    $eventos[] = self::evento('contrato', $contrato->id, $tipo, $fecha, null, trim(($contrato->codigo ?? 'Contrato').' · '.$contrato->referencia),
                        $contrato->estado->etiqueta(), 'contrato', route('contratos.show', $contrato->id), $texto);
                }
            }
        }

        $garantias = GarantiaContrato::query()->whereIn('contrato_id', Contrato::query()->whereIn('proyecto_id', $proyectos)->select('id'))
            ->whereBetween('fecha_vencimiento', [$d, $h])->orderBy('id')->get(['id', 'contrato_id', 'codigo', 'tipo', 'fecha_vencimiento']);
        foreach ($garantias as $garantia) {
            $eventos[] = self::evento('garantia', $garantia->id, 'vencimiento', self::civil($garantia->getRawOriginal('fecha_vencimiento')), null,
                trim(($garantia->codigo ?? 'Garantía').' · '.$garantia->tipo), 'Registrada', 'contrato',
                route('contratos.garantias.show', [$garantia->contrato_id, $garantia->id]), 'Vencimiento de la garantía');
        }

        return $eventos;
    }

    private function reservas(User $actor, CarbonImmutable $desde, CarbonImmutable $hasta, array $filtro): array
    {
        if (! $actor->can('viewAny', Recurso::class)) {
            return [];
        }
        // [desde 00:00, hasta+1 00:00) en la zona de presentación, expresado en UTC; solapamiento con [inicio, fin).
        [$inicio, $fin] = Reserva::limitesDeFechas($desde->toDateString(), $hasta->toDateString());
        $consulta = Reserva::query()->visiblePara($actor)
            ->whereHas('recurso', fn (Builder $r) => $r
                ->when($filtro['area'], fn (Builder $q, int $a) => $q->where('area_id', $a))
                ->when($filtro['proceso'], fn (Builder $q, int $p) => $q->where('proceso_id', $p)))
            ->where('inicio', '<', $fin)->where('fin', '>', $inicio)
            ->when($filtro['estado'] && EstadoReserva::tryFrom($filtro['estado']), fn (Builder $q) => $q->where('estado', $filtro['estado']))
            ->with('recurso:id,codigo,nombre,area_id,proceso_id')->orderBy('inicio')->orderBy('id')
            ->get(['id', 'codigo', 'recurso_id', 'operacion_id', 'actividad_id', 'estado', 'inicio', 'fin']);

        $puedeVer = [];
        $zona = Operacion::ZONA;

        return $consulta->map(function (Reserva $reserva) use ($actor, &$puedeVer, $zona) {
            $recursoId = $reserva->recurso_id;
            $puedeVer[$recursoId] ??= Gate::forUser($actor)->allows('view', $reserva->recurso);
            $local = [$reserva->inicio->timezone($zona), $reserva->fin->timezone($zona)];
            // El último día ocupado: el fin es exclusivo (una reserva que termina a las 00:00 no ocupa ese día).
            $ultimoDia = $local[1]->subSecond()->toDateString();

            return self::evento('reserva', $reserva->id, 'periodo', $local[0]->toDateString(), $ultimoDia,
                ($reserva->codigo ?? 'Reserva').' · '.$reserva->recurso->nombre, $reserva->estado->etiqueta(), 'reserva',
                $puedeVer[$recursoId] ? route('recursos.show', $recursoId) : null, $reserva->periodoLocal().' (fin no incluido)', false,
                $local[0], $local[1]);
        })->all();
    }

    private static function civil(?string $valor): string
    {
        return substr((string) $valor, 0, 10);
    }

    /** Estructura estable del evento. El id incluye tipo, origen, tipo de fecha y fecha (necesario en las previstas). */
    private static function evento(string $tipo, int $origenId, string $tipoFecha, string $dia, ?string $diaFin, string $titulo, string $estado,
        string $categoria, ?string $url, string $contexto, bool $previsto = false, ?CarbonImmutable $inicio = null, ?CarbonImmutable $fin = null): array
    {
        return [
            'id' => "{$tipo}-{$origenId}-{$tipoFecha}-{$dia}",
            'tipo' => $tipo,
            'origen_id' => $origenId,
            'tipo_fecha' => $tipoFecha,
            'titulo' => $titulo,
            'inicio' => $inicio?->format('Y-m-d H:i') ?? $dia,
            'fin' => $fin?->format('Y-m-d H:i'),
            'dia_inicio' => $dia,
            'dia_fin' => $diaFin ?? $dia,
            'todo_el_dia' => $inicio === null,
            'estado' => $estado,
            'categoria' => $categoria,
            'url' => $url,
            'contexto' => $contexto,
            'previsto' => $previsto,
        ];
    }
}
