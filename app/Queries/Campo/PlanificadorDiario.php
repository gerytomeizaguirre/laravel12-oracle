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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Planificador diario (docs/PLANIFICADOR.md): por persona de campo visible, los trabajos de un día (tareas sin completar
 * por fecha prevista y mantenimientos programados o en ejecución por fecha programada), su ausencia, las horas
 * registradas y lo atrasado. Cada trabajo indica si el actor puede reasignarlo y a qué ruta existente se envía
 * (las mismas acciones y reglas de la ficha del mantenimiento o de la tarea). Solo consulta.
 */
class PlanificadorDiario
{
    public const MAX_PERSONAS = 100;

    /** @return array{fecha: string, filas: Collection<int, array<string, mixed>>, truncado: bool} */
    public function dia(User $actor, string $fecha, ?int $cuadrillaId = null, ?int $especialidadId = null): array
    {
        $dia = CarbonImmutable::createFromFormat('!Y-m-d', $fecha, Operacion::ZONA);
        $fecha = $dia->toDateString();
        $hoy = now(Operacion::ZONA)->toDateString();
        $personas = self::personas($actor, $cuadrillaId, $especialidadId)->with('especialidades:id,codigo,nombre')
            ->limit(self::MAX_PERSONAS + 1)->get(['users.id', 'users.name', 'users.rol']);
        $truncado = $personas->count() > self::MAX_PERSONAS;
        $personas = $personas->take(self::MAX_PERSONAS);
        $ids = $personas->pluck('id')->all() ?: [0];

        $tareas = TareaTrabajo::query()->whereIn('responsable_id', $ids)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', $fecha)->with(['mantenimiento:id,codigo,activo_id,estado', 'mantenimiento.activo:id,codigo,nombre', 'proyecto:id,codigo'])
            ->orderBy('id')->get();
        $mantenimientos = Mantenimiento::query()->whereIn('responsable_id', $ids)
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value])
            ->whereDate('fecha_programada', $fecha)->with('activo:id,codigo,nombre,proceso_id,activo')->orderBy('id')->get();
        $atrasadas = TareaTrabajo::query()->whereIn('responsable_id', $ids)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', '<', $hoy)->selectRaw('responsable_id, count(*) as n')->groupBy('responsable_id')->pluck('n', 'responsable_id');
        $ausencias = Ausencia::query()->vigentes()->whereIn('user_id', $ids)->entre($fecha, $fecha)->get();
        $tramos = RegistroTiempo::query()->vigentes()->whereIn('user_id', $ids)->whereNotNull('fin')
            ->where('inicio', '>=', $dia->startOfDay()->utc())->where('inicio', '<', $dia->addDay()->startOfDay()->utc())->get(['id', 'user_id', 'inicio', 'fin']);
        $integrantes = CuadrillaIntegrante::query()->whereNull('hasta')->whereIn('user_id', $ids)->with('cuadrilla:id,codigo')->get()->keyBy('user_id');
        $gate = Gate::forUser($actor);

        $filas = $personas->map(function (User $p) use ($tareas, $mantenimientos, $atrasadas, $ausencias, $tramos, $integrantes, $gate) {
            $trabajos = $mantenimientos->where('responsable_id', $p->id)->map(fn (Mantenimiento $m) => [
                'clave' => 'm'.$m->id, 'tipo' => 'mantenimiento', 'codigo' => $m->codigo, 'titulo' => $m->nombre,
                'detalle' => $m->activo ? $m->activo->codigo.' · '.$m->activo->nombre : null, 'estado' => $m->estado->etiqueta(),
                'url' => $gate->allows('view', $m) ? route('mantenimientos.show', $m) : null,
                'reasignar' => $gate->allows('update', $m) ? route('mantenimientos.responsable', $m) : null,
            ])->concat($tareas->where('responsable_id', $p->id)->map(fn (TareaTrabajo $t) => [
                'clave' => 't'.$t->id, 'tipo' => 'tarea', 'codigo' => $t->mantenimiento?->codigo ?? $t->proyecto?->codigo, 'titulo' => $t->descripcion,
                'detalle' => $t->mantenimiento?->activo ? $t->mantenimiento->activo->codigo.' · '.$t->mantenimiento->activo->nombre : null,
                'estado' => $t->estado->etiqueta(),
                'url' => $gate->allows('view', $t) ? route('tareas-trabajo.show', $t) : null,
                'reasignar' => $gate->allows('gestionar', $t) ? route('tareas-trabajo.responsable', $t) : null,
            ]))->values();
            $ausencia = $ausencias->firstWhere('user_id', $p->id);

            return [
                'persona' => $p, 'cuadrilla' => $integrantes->get($p->id)?->cuadrilla?->codigo, 'lider' => (bool) $integrantes->get($p->id)?->lider,
                'trabajos' => $trabajos, 'atrasadas' => (int) ($atrasadas[$p->id] ?? 0),
                'minutos' => $tramos->where('user_id', $p->id)->sum(fn (RegistroTiempo $r) => $r->minutos()),
                'ausencia' => $ausencia === null ? null : ($gate->allows('verDetalle', $ausencia) ? $ausencia->tipo->etiqueta() : 'Ausente'),
            ];
        })->values();

        return ['fecha' => $fecha, 'filas' => $filas, 'truncado' => $truncado];
    }

    /** Personal visible filtrado por cuadrilla vigente y especialidad. @return Builder<User> */
    public static function personas(User $actor, ?int $cuadrillaId, ?int $especialidadId): Builder
    {
        return PersonalCampo::visiblePara($actor)
            ->when($cuadrillaId, fn (Builder $q, int $id) => $q->whereIn('users.id', CuadrillaIntegrante::query()->whereNull('hasta')->where('cuadrilla_id', $id)->select('user_id')))
            ->when($especialidadId, fn (Builder $q, int $id) => $q->whereHas('especialidades', fn (Builder $e) => $e->where('especialidades.id', $id)))
            ->orderBy('users.name');
    }
}
