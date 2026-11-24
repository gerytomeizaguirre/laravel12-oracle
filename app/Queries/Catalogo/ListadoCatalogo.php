<?php

namespace App\Queries\Catalogo;

use App\Enums\NivelAplicacion;
use App\Enums\Periodicidad;
use App\Models\Activo;
use App\Models\AplicacionCatalogo;
use App\Models\CatalogoActividad;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Consultas de M4 siempre acotadas por CatalogoActividad::visiblePara y AplicacionCatalogo::visiblePara. */
class ListadoCatalogo
{
    public const ACCIONES = [
        'catalogo_actividad.creada' => 'Plantilla registrada',
        'catalogo_actividad.versionada' => 'Nueva versión publicada',
        'catalogo_actividad.activada' => 'Plantilla activada', 'catalogo_actividad.desactivada' => 'Plantilla desactivada',
        'catalogo_actividad.aplicacion_agregada' => 'Regla de aplicabilidad agregada',
        'catalogo_actividad.aplicacion_retirada' => 'Regla de aplicabilidad retirada',
        'catalogo_actividad.aplicacion_reactivada' => 'Regla de aplicabilidad reactivada',
    ];

    public const CAMPOS = [
        'codigo' => 'código', 'nombre' => 'nombre', 'descripcion' => 'descripción', 'objetivo' => 'objetivo',
        'indicaciones' => 'indicaciones', 'evidencia_requerida' => 'evidencia requerida', 'evidencia_detalle' => 'detalle de evidencia',
        'periodicidad' => 'periodicidad', 'criterios' => 'criterios de cumplimiento', 'activo' => 'estado', 'aplicabilidad' => 'aplicabilidad',
    ];

    public function __construct(private ActividadesAplicables $aplicables) {}

    public function consulta(User $actor, array $filtros): Builder
    {
        $reglas = [];
        foreach (NivelAplicacion::cases() as $nivel) {
            $reglas['aplicaciones as reglas_'.$nivel->value.'_count'] = fn (Builder $q) => $q->where('aplicaciones_catalogo.nivel', $nivel->value)
                ->where('aplicaciones_catalogo.activo', true)->visiblePara($actor);
        }
        $consulta = CatalogoActividad::query()->visiblePara($actor)
            ->with(['versionActual' => fn ($q) => $q->withCount('criterios')])->withCount($reglas);

        if ($q = trim($filtros['q'] ?? '')) {
            $consulta->where(fn (Builder $b) => $b->whereLike('catalogo_actividades.codigo', '%'.$q.'%')
                ->orWhereHas('versionActual', fn (Builder $v) => $v->whereLike('nombre', '%'.$q.'%')));
        }
        if ($periodicidad = $filtros['periodicidad'] ?? null) {
            $consulta->whereHas('versionActual', fn (Builder $v) => $v->where('periodicidad', $periodicidad));
        }
        if ($estado = $filtros['estado'] ?? null) {
            $consulta->where('catalogo_actividades.activo', $estado === 'activas');
        }
        $contexto = $this->aplicables->contextoDeFiltro($actor, $filtros);
        if ($contexto === false) {
            $consulta->whereRaw('1 = 0');
        } elseif ($contexto) {
            ActividadesAplicables::filtrar($consulta, $actor, $contexto);
        }

        $orden = $filtros['orden'] ?? 'codigo';
        match ($orden) {
            'recientes' => $consulta->orderByDesc('catalogo_actividades.id'),
            'nombre' => $consulta->orderBy(VersionCatalogoActividad::query()->select('nombre')
                ->whereColumn('catalogo_actividad_id', 'catalogo_actividades.id')->orderByDesc('numero')->limit(1))
                ->orderBy('catalogo_actividades.id'),
            default => $consulta->orderBy('catalogo_actividades.codigo'),
        };

        return $consulta;
    }

    /** @return array<string, int> */
    public function contadores(User $actor): array
    {
        $base = fn () => CatalogoActividad::query()->visiblePara($actor);
        $porPeriodicidad = fn (array $tipos) => $base()->where('catalogo_actividades.activo', true)
            ->whereHas('versionActual', fn (Builder $v) => $v->whereIn('periodicidad', $tipos))->count();

        return [
            'total' => $base()->count(),
            'activas' => $base()->where('catalogo_actividades.activo', true)->count(),
            'tiempo' => $porPeriodicidad([Periodicidad::Tiempo->value, Periodicidad::TiempoYUso->value]),
            'uso' => $porPeriodicidad([Periodicidad::Uso->value, Periodicidad::TiempoYUso->value]),
            'bajo_demanda' => $porPeriodicidad([Periodicidad::BajoDemanda->value]),
            'evidencia' => $base()->where('catalogo_actividades.activo', true)
                ->whereHas('versionActual', fn (Builder $v) => $v->where('evidencia_requerida', true))->count(),
        ];
    }

    /** Filtros de contexto: procesos visibles (con historia), sus subáreas, tipos habilitados y activos visibles. */
    public function opcionesFiltro(User $actor): array
    {
        $procesos = Proceso::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']);
        $ids = $procesos->pluck('id');

        return [
            'procesos' => $procesos,
            'subareas' => Subarea::query()->whereIn('proceso_id', $ids)->orderBy('codigo')->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']),
            'tipos' => TipoActivo::query()->whereHas('procesos', fn (Builder $q) => $q->whereIn('procesos.id', $ids))
                ->with(['procesos' => fn ($q) => $q->whereIn('procesos.id', $ids)->select('procesos.id')])
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']),
            'activos' => Activo::query()->visiblePara($actor)->orderBy('codigo')
                ->get(['id', 'codigo', 'nombre', 'proceso_id', 'subarea_id', 'tipo_activo_id', 'activo']),
        ];
    }

    /** Destinos ofrecidos para nuevas reglas: solo vigentes (los inactivos no se ofrecen). */
    public function opcionesAplicacion(): array
    {
        $procesos = Proceso::query()->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
        $ids = $procesos->pluck('id');

        return [
            'procesosAplicacion' => $procesos,
            'subareasAplicacion' => Subarea::query()->whereIn('proceso_id', $ids)->where('activo', true)->orderBy('codigo')
                ->get(['id', 'proceso_id', 'codigo', 'nombre']),
            'tiposAplicacion' => TipoActivo::query()->where('activo', true)
                ->with(['procesos' => fn ($q) => $q->whereIn('procesos.id', $ids)->where('proceso_tipo_activo.activo', true)->select('procesos.id')])
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'activosAplicacion' => Activo::query()->whereIn('proceso_id', $ids)->where('activo', true)
                ->where(fn (Builder $q) => $q->whereNull('subarea_id')->orWhereHas('subarea', fn (Builder $s) => $s->where('activo', true)))
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'proceso_id']),
        ];
    }

    public function aplicaciones(User $actor, CatalogoActividad $plantilla): LengthAwarePaginator
    {
        return AplicacionCatalogo::query()->where('catalogo_actividad_id', $plantilla->id)->visiblePara($actor)
            ->with(['proceso:id,codigo,nombre,activo', 'subarea:id,codigo,nombre,activo', 'tipo:id,codigo,nombre,activo',
                'activoIndividual:id,codigo,nombre,activo,proceso_id'])
            ->orderByDesc('activo')->orderBy('proceso_id')->orderBy('nivel')->orderBy('id')
            ->paginate(15, ['*'], 'reglas');
    }

    public function historial(CatalogoActividad $plantilla): LengthAwarePaginator
    {
        return DB::table('eventos_auditoria as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'catalogo_actividad')->where('e.entidad_id', $plantilla->id)
            ->orderByDesc('e.id')->paginate(10, ['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'u.name as actor'], 'historial');
    }

    /** @return Collection<int, string> etiquetas de campos auditados */
    public static function campos(?string $json): Collection
    {
        return collect(json_decode($json ?? '[]', true) ?: [])->map(fn ($c) => self::CAMPOS[$c] ?? $c);
    }
}
