<?php

namespace App\Queries\Recursos;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTecnico;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Consulta autorizada del catálogo de recursos con su disponibilidad (pantalla 16). */
class ListadoRecursos
{
    public const POR_PAGINA = 15;

    public function __construct(private OcupacionRecurso $ocupacion) {}

    public function consulta(User $usuario, array $filtros, bool $conCategoria = true): Builder
    {
        $consulta = Recurso::query()->visiblePara($usuario);

        if ($filtros['q'] !== null) {
            $termino = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filtros['q'])).'%';
            $consulta->where(fn (Builder $q) => $q
                ->whereRaw("lower(recursos.codigo) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(recursos.nombre) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(coalesce(recursos.marca_modelo, '')) like ? escape '!'", [$termino])
                ->orWhereRaw("lower(coalesce(recursos.numero_serie, '')) like ? escape '!'", [$termino]));
        }

        return $consulta
            ->when($conCategoria && $filtros['categoria'], fn (Builder $q) => $q->where('recursos.categoria', $filtros['categoria']))
            ->when($filtros['tipo'], fn (Builder $q, string $tipo) => $q->where('recursos.tipo', $tipo))
            ->when($filtros['estado'], fn (Builder $q, string $estado) => $q->where('recursos.estado', $estado))
            ->when($filtros['area'], fn (Builder $q, int $area) => $q->where('recursos.area_id', $area))
            ->when($filtros['proceso'] ?? null, fn (Builder $q, int $proceso) => $q->where('recursos.proceso_id', $proceso));
    }

    /**
     * Página del catálogo. Cada recurso lleva «ocupada» (máxima en el período consultado, o actual)
     * y «usos» (reservas en uso visibles para la cuenta, con su operación).
     */
    public function paginar(User $usuario, array $filtros): LengthAwarePaginator
    {
        $consulta = $this->consulta($usuario, $filtros)->with(['area:id,codigo,nombre', 'proceso:id,codigo,nombre', 'activo:id,codigo,nombre,estado_tecnico,activo']);
        match ($filtros['orden']) {
            'nombre' => $consulta->orderBy('nombre')->orderBy('id'),
            'recientes' => $consulta->latest('created_at')->orderByDesc('id'),
            default => $consulta->orderBy('codigo'),
        };
        $pagina = $consulta->paginate(self::POR_PAGINA)->withQueryString();

        $ids = $pagina->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ocupadas = $usuario->rolDefinido() === Rol::Auditor ? [] : ($filtros['desde'] !== null
            ? $this->ocupacion->porRecurso($ids, $filtros['desde'], $filtros['hasta'])
            : $this->ocupacion->actualPorRecurso($ids));
        $usos = $ids === [] ? collect() : Reserva::query()->visiblePara($usuario)->whereIn('recurso_id', $ids)
            ->where('estado', EstadoReserva::EnUso->value)->with('operacion:id,codigo,nombre')
            ->orderBy('inicio')->get(['id', 'codigo', 'recurso_id', 'operacion_id', 'fin', 'estado', 'cantidad'])->groupBy('recurso_id');

        $pagina->getCollection()->each(function (Recurso $recurso) use ($ocupadas, $usos) {
            $recurso->setAttribute('ocupada', $ocupadas[$recurso->id] ?? 0);
            $recurso->setRelation('usos', $usos[$recurso->id] ?? collect());
        });

        return $pagina;
    }

    /** @return array{total: int, disponibles: int, en_uso: int, no_disponibles: int, por_categoria: array<string, int>} */
    public function contadores(User $usuario): array
    {
        // M9.1: «disponible» exige además que el activo M3 vinculado, si lo hay, esté habilitado y operativo.
        $fila = Recurso::query()->visiblePara($usuario)->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when estado = ? and (activo_id is null or exists (select 1 from activos a where a.id = recursos.activo_id'
                .' and a.activo = ? and a.estado_tecnico = ?)) then 1 else 0 end), 0) as disponibles',
                [EstadoRecurso::Disponible->value, true, EstadoTecnico::Operativo->value])
            ->first();
        $porCategoria = Recurso::query()->visiblePara($usuario)->toBase()->groupBy('categoria')
            ->selectRaw('categoria, count(*) as total')->pluck('total', 'categoria');

        return [
            'total' => (int) $fila->total,
            'disponibles' => (int) $fila->disponibles,
            'en_uso' => Recurso::query()->visiblePara($usuario)
                ->whereHas('reservas', fn (Builder $q) => $q->where('estado', EstadoReserva::EnUso->value)
                    ->when($usuario->rolDefinido() === Rol::Auditor, fn (Builder $r) => $r->visiblePara($usuario)))->count(),
            'no_disponibles' => (int) $fila->total - (int) $fila->disponibles,
            'por_categoria' => collect(CategoriaRecurso::cases())->mapWithKeys(fn (CategoriaRecurso $c) => [$c->value => (int) ($porCategoria[$c->value] ?? 0)])->all(),
        ];
    }

    public function areasFiltrables(User $usuario): Collection
    {
        return Area::query()->whereIn('id', Recurso::query()->visiblePara($usuario)->select('area_id'))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    /** M9.1: procesos presentes en los recursos visibles (un ID ajeno en el filtro no amplía el alcance). */
    public function procesosFiltrables(User $usuario): Collection
    {
        return Proceso::query()->whereIn('id', Recurso::query()->visiblePara($usuario)->whereNotNull('proceso_id')->select('proceso_id'))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    /** Valor del filtro de período en hora local, para volver a mostrarlo en el formulario. */
    public static function local(?CarbonImmutable $instante): ?string
    {
        return $instante?->timezone(Operacion::ZONA)->format('Y-m-d\TH:i');
    }
}
