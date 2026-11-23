<?php

namespace App\Queries\Usuarios;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ListadoUsuarios
{
    public const POR_PAGINA = 15;

    /** @param  array{q: ?string, rol: ?string, estado: ?string, area: ?int, orden: string}  $filtros */
    public function paginar(array $filtros): LengthAwarePaginator
    {
        $consulta = User::query()->select([
            'id', 'name', 'email', 'cargo', 'rol', 'activo', 'contrasena_pendiente', 'area_id', 'created_at',
        ])->with('area:id,codigo,nombre,activo');

        if ($filtros['area'] !== null) {
            $consulta->where('area_id', $filtros['area']);
        }

        if ($filtros['q'] !== null) {
            // Búsqueda parametrizada; los comodines escritos por el usuario se tratan como texto.
            $termino = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filtros['q'])).'%';
            $consulta->where(fn (Builder $q) => $q
                ->whereRaw("lower(name) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(email) like ? escape '!'", [$termino]));
        }

        if ($filtros['rol'] !== null) {
            $consulta->where('rol', $filtros['rol']);
        }

        match ($filtros['estado']) {
            'activos' => $consulta->where('activo', true),
            'inactivos' => $consulta->where('activo', false),
            'pendientes' => $consulta->where('contrasena_pendiente', true),
            default => null,
        };

        match ($filtros['orden']) {
            'recientes' => $consulta->latest('created_at')->orderByDesc('id'),
            default => $consulta->orderBy('name')->orderBy('id'),
        };

        return $consulta->paginate(self::POR_PAGINA)->withQueryString();
    }

    /** @return array{total: int, activos: int, inactivos: int, pendientes: int} */
    public function contadores(): array
    {
        $fila = User::query()->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when activo = ? then 1 else 0 end), 0) as activos', [true])
            ->selectRaw('coalesce(sum(case when contrasena_pendiente = ? then 1 else 0 end), 0) as pendientes', [true])
            ->first();

        $total = (int) $fila->total;
        $activos = (int) $fila->activos;

        return ['total' => $total, 'activos' => $activos, 'inactivos' => $total - $activos, 'pendientes' => (int) $fila->pendientes];
    }
}
