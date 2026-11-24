<?php

namespace App\Queries\Procesos;

use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ListadoProcesos
{
    public const ACCIONES = [
        'proceso.creado' => 'Proceso registrado', 'proceso.actualizado' => 'Proceso actualizado',
        'proceso.activado' => 'Proceso activado', 'proceso.desactivado' => 'Proceso desactivado',
        'proceso.acceso_concedido' => 'Acceso explícito concedido', 'proceso.acceso_revocado' => 'Acceso explícito revocado',
        'subarea.creado' => 'Subárea registrada', 'subarea.actualizado' => 'Subárea actualizada',
        'subarea.activado' => 'Subárea activada', 'subarea.desactivado' => 'Subárea desactivada',
    ];

    public const CAMPOS = [
        'codigo' => 'código', 'nombre' => 'nombre', 'descripcion' => 'descripción', 'area_id' => 'área administrativa',
        'responsable_id' => 'responsable', 'activo' => 'estado', 'proceso_id' => 'proceso', 'accesos' => 'accesos',
    ];

    public function filtrar(Builder $consulta, array $filtros): Builder
    {
        if ($q = trim($filtros['q'] ?? '')) {
            $consulta->where(fn (Builder $b) => $b->whereLike('codigo', '%'.$q.'%')->orWhereLike('nombre', '%'.$q.'%'));
        }
        if ($estado = $filtros['estado'] ?? null) {
            $consulta->where('activo', $estado === 'activos');
        }
        if ($responsable = $filtros['responsable'] ?? null) {
            $responsable === 'con' ? $consulta->whereNotNull('responsable_id') : $consulta->whereNull('responsable_id');
        }
        $orden = $filtros['orden'] ?? 'codigo';
        $orden === 'recientes' ? $consulta->orderByDesc('id') : $consulta->orderBy(in_array($orden, ['codigo', 'nombre'], true) ? $orden : 'codigo')->orderBy('id');

        return $consulta;
    }

    public function contadores(User $actor): array
    {
        $consulta = Proceso::query()->visiblePara($actor);

        return [
            'total' => (clone $consulta)->count(),
            'activos' => (clone $consulta)->where('activo', true)->count(),
            'subareas' => Subarea::query()->visiblePara($actor)->where('activo', true)
                ->whereHas('proceso', fn ($q) => $q->where('activo', true))->count(),
            'sin_subareas' => (clone $consulta)->doesntHave('subareas')->count(),
        ];
    }

    public function historial(Proceso|Subarea $ficha): LengthAwarePaginator
    {
        return DB::table('eventos_auditoria as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', $ficha instanceof Proceso ? 'proceso' : 'subarea')->where('e.entidad_id', $ficha->id)
            ->orderByDesc('e.id')->paginate(10, ['e.accion', 'e.campos', 'e.created_at', 'u.name as actor'], 'historial');
    }
}
