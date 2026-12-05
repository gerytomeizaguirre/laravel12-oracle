<?php

namespace App\Queries\Activos;

use App\Enums\EstadoTecnico;
use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Consultas de M3 siempre acotadas por Activo::visiblePara (asignación explícita al proceso). */
class ListadoActivos
{
    public const ACCIONES = [
        'activo.creado' => 'Activo registrado', 'activo.actualizado' => 'Ficha actualizada',
        'activo.estado_tecnico' => 'Estado técnico actualizado',
        'activo.activado' => 'Activo habilitado', 'activo.desactivado' => 'Activo desactivado',
        'tipo_activo.creado' => 'Tipo registrado', 'tipo_activo.actualizado' => 'Tipo actualizado',
        'tipo_activo.activado' => 'Tipo activado', 'tipo_activo.desactivado' => 'Tipo desactivado',
        'tipo_activo.aplicado' => 'Habilitado para un proceso', 'tipo_activo.retirado' => 'Retirado de un proceso',
    ];

    public const CAMPOS = [
        'codigo' => 'código', 'nombre' => 'nombre', 'tipo_activo_id' => 'tipo', 'proceso_id' => 'proceso',
        'subarea_id' => 'subárea', 'ubicacion' => 'ubicación', 'marca' => 'marca', 'modelo' => 'modelo',
        'numero_serie' => 'número de serie', 'descripcion' => 'descripción', 'especificaciones' => 'especificaciones',
        'estado_tecnico' => 'estado técnico', 'activo' => 'estado administrativo', 'fecha_puesta_servicio' => 'puesta en servicio',
        'responsable_id' => 'responsable', 'aplicabilidad' => 'aplicabilidad',
    ];

    public function consulta(User $actor, array $filtros): Builder
    {
        $consulta = Activo::query()->visiblePara($actor)
            ->with(['tipo:id,codigo,nombre', 'proceso:id,codigo,nombre,activo', 'subarea:id,proceso_id,codigo,nombre,activo']);
        if ($q = trim($filtros['q'] ?? '')) {
            $consulta->where(fn (Builder $b) => $b->whereLike('activos.codigo', '%'.$q.'%')->orWhereLike('activos.nombre', '%'.$q.'%')
                ->orWhereLike('activos.numero_serie', '%'.$q.'%')->orWhereLike('activos.marca', '%'.$q.'%')
                ->orWhereLike('activos.modelo', '%'.$q.'%'));
        }
        foreach (['proceso_id', 'subarea_id', 'tipo_activo_id', 'estado_tecnico'] as $campo) {
            if (($valor = $filtros[$campo] ?? null) !== null) {
                $consulta->where('activos.'.$campo, $valor);
            }
        }
        if ($estado = $filtros['estado'] ?? null) {
            $consulta->where('activos.activo', $estado === 'activos');
        }
        if (($filtros['cobertura'] ?? null) === 'sin_plan') {
            CoberturaPreventiva::sinPlan($consulta);
        }
        $orden = $filtros['orden'] ?? 'codigo';
        $orden === 'recientes' ? $consulta->orderByDesc('activos.id')
            : $consulta->orderBy('activos.'.(in_array($orden, ['codigo', 'nombre'], true) ? $orden : 'codigo'))->orderBy('activos.id');

        return $consulta;
    }

    /** @return array<string, int> */
    public function contadores(User $actor): array
    {
        $base = Activo::query()->visiblePara($actor);
        $porEstado = (clone $base)->where('activos.activo', true)->selectRaw('estado_tecnico, count(*) as total')
            ->groupBy('estado_tecnico')->pluck('total', 'estado_tecnico');
        $contadores = ['total' => (clone $base)->count(), 'inactivos' => (clone $base)->where('activos.activo', false)->count(),
            'sin_plan' => CoberturaPreventiva::sinPlan(clone $base)->count()];
        foreach (EstadoTecnico::cases() as $estado) {
            $contadores[$estado->value] = (int) ($porEstado[$estado->value] ?? 0);
        }

        return $contadores;
    }

    /** Opciones de filtro: solo procesos visibles, sus subáreas y los tipos presentes en activos visibles. */
    public function opcionesFiltro(User $actor): array
    {
        $procesos = Proceso::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']);

        return [
            'procesos' => $procesos,
            'subareas' => Subarea::query()->whereIn('proceso_id', $procesos->pluck('id'))->orderBy('codigo')
                ->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']),
            'tipos' => TipoActivo::query()->whereHas('activos', fn (Builder $q) => $q->visiblePara($actor))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
        ];
    }

    public function historial(TipoActivo|Activo $ficha): LengthAwarePaginator
    {
        return DB::table('eventos_auditoria as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', $ficha instanceof TipoActivo ? 'tipo_activo' : 'activo')->where('e.entidad_id', $ficha->id)
            ->orderByDesc('e.id')->paginate(10, ['e.accion', 'e.campos', 'e.created_at', 'u.name as actor'], 'historial');
    }

    /** @return Collection<int, string> etiquetas de campos auditados */
    public static function campos(?string $json): Collection
    {
        return collect(json_decode($json ?? '[]', true) ?: [])->map(fn ($c) => self::CAMPOS[$c] ?? $c);
    }
}
