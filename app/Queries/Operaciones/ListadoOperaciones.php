<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Consulta autorizada de operaciones; base reutilizable para indicadores (M7) e informes (M8). */
class ListadoOperaciones
{
    public const POR_PAGINA = 15;

    /** @param  array{q: ?string, estado: ?string, prioridad: ?string, area: ?int, supervisor: ?int, desde: ?string, hasta: ?string, atrasadas: bool, orden: string, origen?: ?string}  $filtros */
    public function consulta(User $usuario, array $filtros): Builder
    {
        $consulta = Operacion::query()->visiblePara($usuario);

        if ($filtros['q'] !== null) {
            // Búsqueda parametrizada; los comodines del usuario se tratan como texto.
            $termino = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filtros['q'])).'%';
            $consulta->where(fn (Builder $q) => $q
                ->whereRaw("lower(operaciones.codigo) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(operaciones.nombre) like ? escape '!'", [$termino]));
        }

        $consulta
            ->when($filtros['estado'], fn (Builder $q, string $estado) => $q->where('operaciones.estado', $estado))
            ->when($filtros['prioridad'], fn (Builder $q, string $prioridad) => $q->where('operaciones.prioridad', $prioridad))
            ->when($filtros['area'], fn (Builder $q, int $area) => $q->where('operaciones.area_id', $area))
            ->when($filtros['supervisor'], fn (Builder $q, int $supervisor) => $q->where('operaciones.supervisor_id', $supervisor))
            // Rango de fechas: operaciones cuyo período [inicio, límite] se cruza con el rango indicado.
            ->when($filtros['desde'], fn (Builder $q, string $desde) => $q->where('operaciones.fecha_limite', '>=', $desde))
            ->when($filtros['hasta'], fn (Builder $q, string $hasta) => $q->where('operaciones.fecha_inicio', '<=', $hasta))
            ->when($filtros['atrasadas'], fn (Builder $q) => $q->atrasadas())
            // M6.4: origen de mantenimiento (lista permitida validada en ListarOperacionesSolicitud).
            ->when($filtros['origen'] ?? null, fn (Builder $q, string $origen) => match ($origen) {
                'preventivo' => $q->whereHas('ocurrenciaPreventiva'),
                'correctivo' => $q->whereHas('ordenCorrectiva'),
                default => $q->whereDoesntHave('ocurrenciaPreventiva')->whereDoesntHave('ordenCorrectiva'),
            });

        return $consulta;
    }

    public function paginar(User $usuario, array $filtros): LengthAwarePaginator
    {
        $consulta = $this->consulta($usuario, $filtros)
            ->select(['id', 'codigo', 'nombre', 'objetivo', 'area_id', 'supervisor_id', 'prioridad', 'estado', 'fecha_inicio', 'fecha_limite', 'created_at'])
            ->with(['area:id,codigo,nombre', 'supervisor:id,name', 'ordenCorrectiva:id,operacion_id,origen', 'ocurrenciaPreventiva:id,operacion_id']);

        match ($filtros['orden']) {
            'codigo' => $consulta->orderBy('codigo'),
            'nombre' => $consulta->orderBy('nombre')->orderBy('id'),
            'fecha_limite' => $consulta->orderBy('fecha_limite')->orderBy('id'),
            // Orden de urgencia con valores constantes del enum, nunca con entrada del usuario.
            'prioridad' => $consulta->orderByRaw('case prioridad '.collect(Prioridad::cases())
                ->map(fn (Prioridad $p) => "when '{$p->value}' then {$p->peso()}")->implode(' ').' else 9 end')
                ->orderBy('fecha_limite')->orderBy('id'),
            default => $consulta->latest('created_at')->orderByDesc('id'),
        };

        return $consulta->paginate(self::POR_PAGINA)->withQueryString();
    }

    /**
     * Contadores con el mismo alcance (sin los filtros del formulario); el atraso se calcula al consultar.
     *
     * @return array{total: int, planificadas: int, en_ejecucion: int, atrasadas: int, finalizadas: int}
     */
    public function contadores(User $usuario): array
    {
        $fila = Operacion::query()->visiblePara($usuario)->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as planificadas', [EstadoOperacion::Planificada->value])
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as en_ejecucion', [EstadoOperacion::EnEjecucion->value])
            ->selectRaw('coalesce(sum(case when estado = ? then 1 else 0 end), 0) as finalizadas', [EstadoOperacion::Finalizada->value])
            ->first();

        return [
            'total' => (int) $fila->total,
            'planificadas' => (int) $fila->planificadas,
            'en_ejecucion' => (int) $fila->en_ejecucion,
            'atrasadas' => Operacion::query()->visiblePara($usuario)->atrasadas()->count(),
            'finalizadas' => (int) $fila->finalizadas,
        ];
    }

    /** Opciones de filtro: solo áreas y supervisores presentes en operaciones visibles. */
    public function areasFiltrables(User $usuario): Collection
    {
        return Area::query()->whereIn('id', Operacion::query()->visiblePara($usuario)->select('area_id'))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    public function supervisoresFiltrables(User $usuario): Collection
    {
        return User::query()->whereIn('id', Operacion::query()->visiblePara($usuario)->select('supervisor_id'))
            ->orderBy('name')->get(['id', 'name']);
    }
}
