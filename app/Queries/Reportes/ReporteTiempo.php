<?php

namespace App\Queries\Reportes;

use App\Models\RegistroTiempo;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Equipos de campo (etapa 1): tramos de tiempo trabajado vigentes y cerrados, con el mismo alcance que la consulta de
 * tiempos (RegistroTiempo::visiblePara). Los tramos en curso o anulados no se cuentan.
 */
class ReporteTiempo extends ReporteConsulta
{
    public function clave(): string
    {
        return 'tiempo';
    }

    public function titulo(): string
    {
        return 'Tiempo trabajado';
    }

    public function descripcion(): string
    {
        return 'Horas-persona registradas con el cronómetro de Mi jornada, por persona, mantenimiento, tarea y activo.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function filtros(): array
    {
        return ['infraestructura', 'proyecto', 'activo', 'tipo_activo', 'tipo_mantenimiento', 'persona'];
    }

    public function fechas(): array
    {
        return ['inicio' => ['etiqueta' => 'Inicio del tramo', 'descripcion' => 'Tramos que empezaron dentro del período (hora de America/Tegucigalpa).']];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('inicio', 'Inicio', 'fecha_hora', 16), new Columna('fin', 'Fin', 'fecha_hora', 16), new Columna('persona', 'Persona', 'texto', 20),
            new Columna('infraestructura', 'Infraestructura', 'texto', 18), new Columna('trabajo', 'Mantenimiento / proyecto', 'codigo', 16), new Columna('tipo', 'Tipo', 'texto', 14),
            new Columna('tarea', 'Tarea', 'texto', 24), new Columna('activo', 'Activo', 'codigo', 14), new Columna('minutos', 'Minutos', 'entero', 10),
            new Columna('horas', 'Horas', 'cantidad', 10),
        ];
    }

    public function notas(): array
    {
        return ['Se cuentan solo tramos cerrados y no anulados. Las horas son horas-persona: dos personas en el mismo trabajo suman las dos.'];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = RegistroTiempo::query()->visiblePara($actor)->vigentes()->whereNotNull('registros_tiempo.fin')
            ->when($filtros->infraestructura, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereHas('mantenimiento.activo', fn (Builder $a) => $a->where('infraestructura_id', $filtros->infraestructura->id))
                ->orWhereHas('tarea.proyectoInfraestructura', fn (Builder $p) => $p->where('infraestructura_id', $filtros->infraestructura->id))))
            // Plan v4: activo, tipo de activo, tipo de mantenimiento y persona.
            ->when($filtros->activo, fn (Builder $q, $a) => $q->whereHas('mantenimiento', fn (Builder $m) => $m->where('activo_id', $a->id)))
            ->when($filtros->tipoActivo, fn (Builder $q, $t) => $q->whereHas('mantenimiento.activo', fn (Builder $a) => $a->where('tipo_activo_id', $t->id)))
            ->when($filtros->tipoMantenimiento, fn (Builder $q, string $t) => $q->whereHas('mantenimiento', fn (Builder $m) => $m->where('tipo', $t)))
            ->when($filtros->persona, fn (Builder $q, $u) => $q->where('registros_tiempo.user_id', $u->id))
            ->when($filtros->proyecto, fn (Builder $q, $p) => $q->whereHas('tarea', fn (Builder $t) => $t->where('proyecto_infraestructura_id', $p->id)))
            ->orderBy('registros_tiempo.inicio')->orderBy('registros_tiempo.id');

        return self::rango($consulta, 'registros_tiempo.inicio', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['usuario:id,name', 'tarea:id,descripcion,proyecto_infraestructura_id', 'mantenimiento:id,codigo,tipo,activo_id', 'mantenimiento.activo:id,codigo,infraestructura_id',
            'mantenimiento.activo.infraestructura:id,nombre',
            'tarea.proyectoInfraestructura:id,codigo,infraestructura_id', 'tarea.proyectoInfraestructura.infraestructura:id,nombre']);

        return $modelos->map(function (RegistroTiempo $r) {
            $minutos = $r->minutos();

            return array_filter([
                'inicio' => Formato::local($r->inicio), 'fin' => Formato::local($r->fin), 'persona' => $r->usuario?->name,
                'infraestructura' => $r->mantenimiento?->activo?->infraestructura?->nombre ?? $r->tarea?->proyectoInfraestructura?->infraestructura?->nombre,
                'trabajo' => $r->mantenimiento?->codigo ?? $r->tarea?->proyectoInfraestructura?->codigo,
                'tipo' => $r->mantenimiento ? $r->mantenimiento->tipo?->etiqueta() : 'Proyecto',
                'tarea' => $r->tarea?->descripcion, 'activo' => $r->mantenimiento?->activo?->codigo,
                'minutos' => $minutos, 'horas' => number_format($minutos / 60, 3, '.', ''),
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $tramos = $this->consulta($actor, $filtros)->get(['registros_tiempo.id', 'registros_tiempo.user_id', 'registros_tiempo.inicio', 'registros_tiempo.fin']);
        $minutos = $tramos->sum(fn (RegistroTiempo $r) => $r->minutos());

        return [
            self::total('Tramos', $tramos->count()),
            self::total('Personas', $tramos->pluck('user_id')->unique()->count()),
            self::total('Horas-persona', number_format($minutos / 60, 3, '.', ''), 'cantidad'),
        ];
    }
}
