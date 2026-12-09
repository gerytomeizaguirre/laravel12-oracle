<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoMantenimiento;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\PeriodoIndisponibilidad;
use App\Models\RegistroTiempo;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\ReporteConsulta;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Equipos de campo (etapa 1): confiabilidad por activo visible (Activo::visiblePara) en el período.
 *
 * - **MTTR** (tiempo medio de reparación) = horas-persona registradas con el cronómetro en los correctivos finalizados
 *   en el período ÷ número de esos correctivos. Se muestra también la duración media de inicio a fin del correctivo.
 * - **MTBF** (tiempo medio entre fallas) = horas en servicio del período (período menos las horas fuera de servicio no
 *   programadas) ÷ número de fallas, que son los períodos de indisponibilidad no programados iniciados en el período.
 *   Las paradas programadas no cuentan como falla ni restan tiempo en servicio.
 */
class ReporteConfiabilidad extends ReporteConsulta
{
    public function clave(): string
    {
        return 'confiabilidad';
    }

    public function titulo(): string
    {
        return 'Confiabilidad de los activos (reparación y fallas)';
    }

    public function descripcion(): string
    {
        return 'Correctivos, horas de reparación, fallas y tiempo medio entre fallas de cada activo con actividad en el período.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Activo::class);
    }

    public function filtros(): array
    {
        return ['infraestructura', 'activo', 'tipo_activo'];
    }

    public function fechas(): array
    {
        return ['periodo' => ['etiqueta' => 'Período de análisis', 'descripcion' => 'Correctivos finalizados y fallas iniciadas en el período (hora de America/Tegucigalpa).',
            'aclaracion' => 'el MTBF usa el período hasta hoy como tiempo de observación']];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Activo', 'codigo', 14), new Columna('nombre', 'Nombre', 'texto', 24), new Columna('infraestructura', 'Infraestructura', 'texto', 18),
            new Columna('correctivos', 'Correctivos finalizados', 'entero', 12), new Columna('horas_reparacion', 'Horas-persona de reparación', 'cantidad', 12),
            new Columna('mttr', 'Tiempo medio de reparación (h-persona)', 'cantidad', 11), new Columna('duracion_media', 'Duración media (h)', 'cantidad', 11),
            new Columna('fallas', 'Fallas', 'entero', 8), new Columna('horas_fuera', 'Horas fuera de servicio', 'cantidad', 12),
            new Columna('mtbf', 'Tiempo medio entre fallas (h)', 'cantidad', 11),
        ];
    }

    public function notas(): array
    {
        return [
            'Tiempo medio de reparación (MTTR): horas-persona del cronómetro en correctivos finalizados ÷ correctivos. Sin tiempo registrado queda vacío.',
            'Tiempo medio entre fallas (MTBF): horas en servicio ÷ fallas no programadas. Sin fallas en el período queda vacío.',
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private static function ventana(FiltrosReporte $filtros): array
    {
        [$inicio, $fin] = $filtros->limitesUtc();

        return [$inicio, $fin->min(CarbonImmutable::now())];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        [$inicio, $fin] = $filtros->limitesUtc();

        return Activo::query()->visiblePara($actor)
            ->when($filtros->infraestructura, fn (Builder $q) => $q->where('activos.infraestructura_id', $filtros->infraestructura->id))
            ->when($filtros->activo, fn (Builder $q, $a) => $q->where('activos.id', $a->id))
            ->when($filtros->tipoActivo, fn (Builder $q, $t) => $q->where('activos.tipo_activo_id', $t->id))
            ->where(fn (Builder $q) => $q
                ->whereHas('mantenimientos', fn (Builder $m) => $m->where('tipo', TipoMantenimiento::Correctivo->value)
                    ->where('estado', EstadoMantenimiento::Finalizado->value)->where('finalizado_at', '>=', $inicio)->where('finalizado_at', '<', $fin))
                ->orWhereHas('periodosIndisponibilidad', fn (Builder $p) => $p->where('programada', false)
                    ->where('inicio_real_at', '>=', $inicio)->where('inicio_real_at', '<', $fin)))
            ->orderBy('activos.codigo');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        return $modelos->map(fn (Activo $a) => $this->fila($a))->all();
    }

    /** Las filas dependen del período: se calculan aquí con los filtros guardados en filas(). */
    private ?FiltrosReporte $filtrosActuales = null;

    public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array
    {
        $this->filtrosActuales = $filtros;

        return parent::filas($actor, $filtros, $desde, $cantidad);
    }

    /** @return array<string, mixed> */
    private function fila(Activo $a): array
    {
        $filtros = $this->filtrosActuales;
        [$inicio, $finConsulta] = $filtros->limitesUtc();
        [, $fin] = self::ventana($filtros);
        $a->loadMissing('infraestructura:id,nombre');

        $correctivos = Mantenimiento::query()->where('activo_id', $a->id)->where('tipo', TipoMantenimiento::Correctivo->value)
            ->where('estado', EstadoMantenimiento::Finalizado->value)->where('finalizado_at', '>=', $inicio)->where('finalizado_at', '<', $finConsulta)
            ->get(['id', 'iniciado_at', 'finalizado_at']);
        $minutos = $correctivos->isEmpty() ? 0 : RegistroTiempo::query()->vigentes()->whereNotNull('fin')
            ->whereIn('mantenimiento_id', $correctivos->pluck('id'))->get(['id', 'inicio', 'fin'])->sum(fn (RegistroTiempo $r) => $r->minutos());
        $duraciones = $correctivos->filter(fn ($m) => $m->iniciado_at && $m->finalizado_at)
            ->map(fn ($m) => $m->iniciado_at->diffInSeconds($m->finalizado_at, true) / 3600);

        $periodos = PeriodoIndisponibilidad::query()->where('activo_id', $a->id)->where('programada', false)
            ->where('inicio_real_at', '<', $fin)->where(fn ($q) => $q->whereNull('fin_real_at')->orWhere('fin_real_at', '>', $inicio))
            ->get(['id', 'inicio_real_at', 'fin_real_at']);
        $fallas = $periodos->filter(fn ($p) => $p->inicio_real_at->gte($inicio) && $p->inicio_real_at->lt($finConsulta))->count();
        $segundosFuera = $periodos->sum(fn ($p) => max(0, $p->inicio_real_at->max($inicio)->diffInSeconds(($p->fin_real_at ?? $fin)->min($fin), false)));
        $segundosVentana = max(0, $inicio->diffInSeconds($fin, false));
        $horas = fn (float $h) => number_format($h, 3, '.', '');

        return array_filter([
            'codigo' => $a->codigo, 'nombre' => $a->nombre, 'infraestructura' => $a->infraestructura?->nombre,
            'correctivos' => $correctivos->count(),
            'horas_reparacion' => $horas($minutos / 60),
            'mttr' => $correctivos->isNotEmpty() && $minutos > 0 ? $horas($minutos / 60 / $correctivos->count()) : null,
            'duracion_media' => $duraciones->isNotEmpty() ? $horas($duraciones->avg()) : null,
            'fallas' => $fallas,
            'horas_fuera' => $horas($segundosFuera / 3600),
            'mtbf' => $fallas > 0 ? $horas(max(0, $segundosVentana - $segundosFuera) / 3600 / $fallas) : null,
            '_url' => route('activos.show', $a->id),
        ], fn ($v) => $v !== null);
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $this->filtrosActuales = $filtros;
        $filas = $this->consulta($actor, $filtros)->get()->map(fn (Activo $a) => $this->fila($a));

        return [
            self::total('Activos', $filas->count()),
            self::total('Correctivos finalizados', (int) $filas->sum('correctivos')),
            self::total('Fallas', (int) $filas->sum('fallas')),
        ];
    }
}
