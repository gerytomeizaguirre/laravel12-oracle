<?php

namespace App\Queries\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Consulta autorizada de actividades; base reutilizable para indicadores (M7). */
class ListadoActividades
{
    public const POR_PAGINA = 15;

    /** @param  array{q: ?string, estado: ?string, prioridad: ?string, operacion: ?int, area: ?int, responsable: ?int, mias: bool, atrasadas: bool, orden: string}  $filtros */
    public function consulta(User $usuario, array $filtros): Builder
    {
        $consulta = Actividad::query()->visiblePara($usuario);

        if ($filtros['q'] !== null) {
            // Búsqueda parametrizada por código o nombre de la actividad y títulos de sus tareas.
            $termino = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filtros['q'])).'%';
            $consulta->where(fn (Builder $q) => $q
                ->whereRaw("lower(actividades.codigo) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(actividades.nombre) like ? escape '!'", [$termino])
                ->orWhereHas('tareas', fn (Builder $t) => $t->whereRaw("lower(tareas.titulo) like ? escape '!'", [$termino])));
        }

        $consulta
            ->when($filtros['estado'], fn (Builder $q, string $estado) => $q->where('actividades.estado', $estado))
            ->when($filtros['prioridad'], fn (Builder $q, string $prioridad) => $q->where('actividades.prioridad', $prioridad))
            ->when($filtros['operacion'], fn (Builder $q, int $operacion) => $q->where('actividades.operacion_id', $operacion))
            ->when($filtros['area'], fn (Builder $q, int $area) => $q->whereIn('actividades.operacion_id', Operacion::query()->select('id')->where('area_id', $area)))
            ->when($filtros['responsable'], fn (Builder $q, int $responsable) => $q->where('actividades.responsable_id', $responsable))
            ->when($filtros['atrasadas'], fn (Builder $q) => $q->atrasadas());

        if ($filtros['mias']) {
            // Vista propia: el operador ve sus asignaciones; el supervisor, las de las operaciones que supervisa.
            match ($usuario->rolDefinido()) {
                Rol::Operador => $consulta->where('actividades.responsable_id', $usuario->id),
                Rol::Supervisor => $consulta->whereIn('actividades.operacion_id', Operacion::query()->select('id')->where('supervisor_id', $usuario->id)),
                default => null,
            };
        }

        return $consulta;
    }

    public function paginar(User $usuario, array $filtros): LengthAwarePaginator
    {
        $consulta = $this->consulta($usuario, $filtros)
            ->select(['id', 'codigo', 'operacion_id', 'nombre', 'descripcion', 'responsable_id', 'prioridad', 'estado', 'avance_manual', 'fecha_inicio', 'fecha_limite', 'created_at'])
            ->with(['operacion:id,codigo,nombre,estado,area_id', 'responsable:id,name,cargo'])
            ->conAvance();

        match ($filtros['orden']) {
            'codigo' => $consulta->orderBy('codigo'),
            'fecha_limite' => $consulta->orderBy('fecha_limite')->orderBy('id'),
            'prioridad' => $consulta->orderByRaw('case prioridad '.collect(Prioridad::cases())
                ->map(fn (Prioridad $p) => "when '{$p->value}' then {$p->peso()}")->implode(' ').' else 9 end')
                ->orderBy('fecha_limite')->orderBy('id'),
            default => $consulta->latest('created_at')->orderByDesc('id'),
        };

        return $consulta->paginate(self::POR_PAGINA)->withQueryString();
    }

    /** @return array{total: int, pendientes: int, en_ejecucion: int, atrasadas: int, completadas: int} */
    public function contadores(User $usuario): array
    {
        $fila = Actividad::query()->visiblePara($usuario)->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as pendientes', [EstadoActividad::Pendiente->value])
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as en_ejecucion', [EstadoActividad::EnEjecucion->value])
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as completadas', [EstadoActividad::Completada->value])
            ->first();

        return [
            'total' => (int) $fila->total,
            'pendientes' => (int) $fila->pendientes,
            'en_ejecucion' => (int) $fila->en_ejecucion,
            'atrasadas' => Actividad::query()->visiblePara($usuario)->atrasadas()->count(),
            'completadas' => (int) $fila->completadas,
        ];
    }

    /** Opciones de filtro: solo operaciones, áreas y responsables presentes en actividades visibles. */
    public function operacionesFiltrables(User $usuario): Collection
    {
        return Operacion::query()->whereIn('id', Actividad::query()->visiblePara($usuario)->select('operacion_id'))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    public function areasFiltrables(User $usuario): Collection
    {
        return Area::query()->whereIn('id', Operacion::query()->select('area_id')
            ->whereIn('id', Actividad::query()->visiblePara($usuario)->select('operacion_id')))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    public function responsablesFiltrables(User $usuario): Collection
    {
        return User::query()->whereIn('id', Actividad::query()->visiblePara($usuario)->select('responsable_id'))
            ->orderBy('name')->get(['id', 'name']);
    }
}
