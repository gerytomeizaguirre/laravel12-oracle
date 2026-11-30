<?php

namespace App\Queries\Areas;

use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ListadoAreas
{
    public const POR_PAGINA = 12;

    /** @param  array{q: ?string, estado: ?string, responsable: ?string, orden: string}  $filtros */
    public function paginar(User $usuario, array $filtros): LengthAwarePaginator
    {
        $esAuditor = $usuario->rolDefinido() === Rol::Auditor;
        $consulta = Area::query()->visiblePara($usuario);

        if ($esAuditor) {
            $consulta->select(['id', 'codigo', 'nombre', 'activo']);
        } else {
            $consulta->select(['id', 'codigo', 'nombre', 'descripcion', 'activo', 'responsable_id', 'created_at'])
                ->with('responsable:id,name')
                ->withCount([
                    'integrantes as integrantes_activos_count' => fn (Builder $q) => $q->where('activo', true),
                    'supervisores',
                ]);
        }

        if ($filtros['q'] !== null) {
            // Búsqueda parametrizada; los comodines del usuario se tratan como texto.
            $termino = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filtros['q'])).'%';
            $consulta->where(function (Builder $q) use ($termino, $esAuditor): void {
                $q->whereRaw("lower(areas.codigo) like ? escape '!'", [$termino])
                    ->orWhereRaw("lower(areas.nombre) like ? escape '!'", [$termino]);

                if (! $esAuditor) {
                    $q->orWhereHas('responsable', fn (Builder $r) => $r->whereRaw("lower(name) like ? escape '!'", [$termino]));
                }
            });
        }

        match ($filtros['estado']) {
            'activas' => $consulta->where('activo', true),
            'inactivas' => $consulta->where('activo', false),
            default => null,
        };

        if (! $esAuditor) {
            match ($filtros['responsable']) {
                'con' => $consulta->whereNotNull('responsable_id'),
                'sin' => $consulta->whereNull('responsable_id'),
                default => null,
            };
        }

        match ($filtros['orden']) {
            'nombre' => $consulta->orderBy('nombre')->orderBy('id'),
            'recientes' => $consulta->latest('created_at')->orderByDesc('id'),
            default => $consulta->orderBy('codigo'),
        };

        return $consulta->paginate(self::POR_PAGINA)->withQueryString();
    }

    /**
     * Contadores con el mismo alcance que el listado.
     *
     * @return array{total: int, activas: int, sin_responsable?: int, integrantes?: int}
     */
    public function contadores(User $usuario): array
    {
        $consulta = Area::query()->visiblePara($usuario)->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when activo = ? then 1 else 0 end), 0) as activas', [true]);

        if ($usuario->rolDefinido() === Rol::Auditor) {
            $fila = $consulta->first();

            return [
                'total' => (int) $fila->total,
                'activas' => (int) $fila->activas,
            ];
        }

        $fila = $consulta
            ->selectRaw('coalesce(sum(case when responsable_id is null then 1 else 0 end), 0) as sin_responsable')
            ->first();

        $integrantes = User::query()->where('activo', true)
            ->whereIn('area_id', Area::query()->visiblePara($usuario)->select('id'))
            ->count();

        return [
            'total' => (int) $fila->total,
            'activas' => (int) $fila->activas,
            'sin_responsable' => (int) $fila->sin_responsable,
            'integrantes' => $integrantes,
        ];
    }
}
