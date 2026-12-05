<?php

namespace App\Queries\Campo;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Ausencia;
use App\Models\CuadrillaIntegrante;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Equipos de campo, etapa 2: carga semanal por persona de campo visible (PersonalCampo::visiblePara).
 *
 * Por día: trabajos planificados (tareas sin completar por fecha prevista y mantenimientos programados o en ejecución
 * por fecha programada, de los que es responsable), horas registradas con el cronómetro y ausencia vigente. Avisos:
 * más trabajos que `campo.trabajos_por_dia` (sobrecarga) y trabajo planificado en un día de ausencia. Solo consulta.
 */
class CargaTrabajo
{
    public const MAX_PERSONAS = 200;

    /**
     * @return array{dias: list<string>, filas: Collection<int, array<string, mixed>>, cuadrillas: Collection<int, array<string, mixed>>, umbral: int, jornada: int, truncado: bool}
     */
    public function semana(User $actor, string $lunes, ?int $cuadrillaId = null): array
    {
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $lunes, Operacion::ZONA)->startOfWeek();
        $dias = collect(range(0, 6))->map(fn (int $i) => $inicio->addDays($i)->toDateString())->all();
        [$desde, $hasta] = [$dias[0], $dias[6]];
        $hoy = now(Operacion::ZONA)->toDateString();
        $umbral = max(1, (int) config('campo.trabajos_por_dia', 4));

        $consulta = PersonalCampo::visiblePara($actor)
            ->when($cuadrillaId, fn ($q, int $id) => $q->whereIn('users.id', CuadrillaIntegrante::query()->whereNull('hasta')->where('cuadrilla_id', $id)->select('user_id')))
            ->orderBy('users.name');
        $personas = (clone $consulta)->limit(self::MAX_PERSONAS + 1)->get(['users.id', 'users.name', 'users.rol']);
        $truncado = $personas->count() > self::MAX_PERSONAS;
        $personas = $personas->take(self::MAX_PERSONAS);
        $ids = $personas->pluck('id')->all() ?: [0];

        $tareas = TareaTrabajo::query()->whereIn('responsable_id', $ids)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', '>=', $desde)->whereDate('fecha_prevista', '<=', $hasta)->get(['id', 'responsable_id', 'fecha_prevista']);
        $mantenimientos = Mantenimiento::query()->whereIn('responsable_id', $ids)
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value])
            ->whereDate('fecha_programada', '>=', $desde)->whereDate('fecha_programada', '<=', $hasta)->get(['id', 'responsable_id', 'fecha_programada']);
        $atrasadas = TareaTrabajo::query()->whereIn('responsable_id', $ids)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', '<', $hoy)->selectRaw('responsable_id, count(*) as n')->groupBy('responsable_id')->pluck('n', 'responsable_id');
        $tramos = RegistroTiempo::query()->vigentes()->whereIn('user_id', $ids)->whereNotNull('fin')
            ->where('inicio', '>=', $inicio->utc())->where('inicio', '<', $inicio->addDays(7)->utc())->get(['id', 'user_id', 'inicio', 'fin']);
        $ausencias = Ausencia::query()->vigentes()->whereIn('user_id', $ids)->entre($desde, $hasta)->with('usuario')->get();
        $integrantes = CuadrillaIntegrante::query()->whereNull('hasta')->whereIn('user_id', $ids)->with('cuadrilla:id,codigo,nombre')->get()->keyBy('user_id');

        $filas = $personas->map(function (User $p) use ($dias, $tareas, $mantenimientos, $tramos, $ausencias, $atrasadas, $integrantes, $umbral, $actor) {
            $porDia = [];
            foreach ($dias as $dia) {
                $trabajos = $tareas->where('responsable_id', $p->id)->filter(fn ($t) => $t->fecha_prevista->toDateString() === $dia)->count()
                    + $mantenimientos->where('responsable_id', $p->id)->filter(fn ($m) => $m->fecha_programada->toDateString() === $dia)->count();
                $ausencia = $ausencias->where('user_id', $p->id)->first(fn (Ausencia $a) => $a->cubre($dia));
                $porDia[$dia] = [
                    'trabajos' => $trabajos,
                    'minutos' => $tramos->where('user_id', $p->id)->filter(fn (RegistroTiempo $r) => $r->inicio->timezone(Operacion::ZONA)->toDateString() === $dia)
                        ->sum(fn (RegistroTiempo $r) => $r->minutos()),
                    'ausencia' => $ausencia === null ? null : (Gate::forUser($actor)->allows('verDetalle', $ausencia) ? $ausencia->tipo->etiqueta() : 'Ausente'),
                    'alerta' => $ausencia !== null && $trabajos > 0 ? 'ausente_con_trabajo' : ($trabajos > $umbral ? 'sobrecarga' : null),
                ];
            }
            $integrante = $integrantes->get($p->id);

            return [
                'persona' => $p, 'cuadrilla' => $integrante?->cuadrilla, 'lider' => (bool) $integrante?->lider, 'dias' => $porDia,
                'trabajos' => array_sum(array_column($porDia, 'trabajos')), 'minutos' => array_sum(array_column($porDia, 'minutos')),
                'atrasadas' => (int) ($atrasadas[$p->id] ?? 0), 'alertas' => count(array_filter(array_column($porDia, 'alerta'))),
            ];
        })->values();

        $cuadrillas = $filas->filter(fn ($f) => $f['cuadrilla'] !== null)->groupBy(fn ($f) => $f['cuadrilla']->id)->map(fn (Collection $g) => [
            'cuadrilla' => $g->first()['cuadrilla'], 'integrantes' => $g->count(), 'trabajos' => $g->sum('trabajos'), 'minutos' => $g->sum('minutos'),
            'alertas' => $g->sum('alertas'), 'ausentes_hoy' => $g->filter(fn ($f) => ($f['dias'][now(Operacion::ZONA)->toDateString()]['ausencia'] ?? null) !== null)->count(),
        ])->values();

        return ['dias' => $dias, 'filas' => $filas, 'cuadrillas' => $cuadrillas, 'umbral' => $umbral, 'jornada' => (int) config('campo.horas_jornada', 8), 'truncado' => $truncado];
    }
}
