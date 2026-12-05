<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoSla;
use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Queries\Mantenimientos\SlaMantenimiento;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Plazos de atención (SLA) de mantenimientos correctivos con prioridad (docs/SLA_MANTENIMIENTOS.md), con el alcance
 * de Mantenimiento::visiblePara, registrados en el período. Usa SlaMantenimiento, igual que la ficha y la lista.
 */
class ReporteSlaMantenimientos extends ReporteConsulta
{
    public function __construct(private SlaMantenimiento $sla) {}

    public function clave(): string
    {
        return 'sla_mantenimientos';
    }

    public function titulo(): string
    {
        return 'Cumplimiento de plazos de mantenimientos (SLA)';
    }

    public function descripcion(): string
    {
        return 'Inicio y finalización de cada mantenimiento correctivo frente a los plazos de su prioridad.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Mantenimiento::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso'];
    }

    public function fechas(): array
    {
        return ['registro' => ['etiqueta' => 'Registro del mantenimiento', 'descripcion' => 'Correctivos registrados en el período (hora de America/Tegucigalpa).',
            'aclaracion' => 'situación de los plazos a la fecha de generación']];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Mantenimiento', 'codigo', 14), new Columna('nombre', 'Nombre', 'texto', 26), new Columna('activo', 'Activo', 'codigo', 12),
            new Columna('proceso', 'Proceso', 'codigo', 12), new Columna('prioridad', 'Prioridad', 'texto', 10), new Columna('registro', 'Registro', 'fecha_hora', 16),
            new Columna('vence_respuesta', 'Vence inicio', 'fecha_hora', 16), new Columna('respuesta', 'Inicio', 'fecha_hora', 16),
            new Columna('estado_respuesta', 'Inicio SLA', 'texto', 12),
            new Columna('vence_resolucion', 'Vence finalización', 'fecha_hora', 16), new Columna('resolucion', 'Finalización', 'fecha_hora', 16),
            new Columna('estado_resolucion', 'Finalización SLA', 'texto', 14),
        ];
    }

    public function notas(): array
    {
        return ['Plazos en horas naturales desde el registro. Cada mantenimiento usa la versión vigente cuando se fijó su prioridad. Solo correctivos con prioridad.'];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Mantenimiento::query()->visiblePara($actor)->where('mantenimientos.tipo', TipoMantenimiento::Correctivo->value)
            ->whereNotNull('mantenimientos.prioridad_fijada_at')
            ->when($filtros->proceso, fn (Builder $q) => $q->whereHas('activo', fn (Builder $a) => $a->where('proceso_id', $filtros->proceso->id)))
            ->when($filtros->area, fn (Builder $q) => $q->whereHas('activo.proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)))
            ->orderBy('mantenimientos.created_at')->orderBy('mantenimientos.id');

        return self::rango($consulta, 'mantenimientos.created_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['activo:id,codigo,proceso_id', 'activo.proceso:id,codigo']);
        $politicas = SlaMantenimiento::politicas();

        return $modelos->map(function (Mantenimiento $m) use ($politicas) {
            $e = $this->sla->evaluar($m, $politicas);

            return array_filter([
                'codigo' => $m->codigo, 'nombre' => $m->nombre, 'activo' => $m->activo?->codigo, 'proceso' => $m->activo?->proceso?->codigo,
                'prioridad' => $m->prioridad?->etiqueta(), 'registro' => Formato::local($m->created_at),
                'vence_respuesta' => Formato::local($e['respuesta']['vence']), 'respuesta' => Formato::local($e['respuesta']['real']),
                'estado_respuesta' => $e['respuesta']['estado']->etiqueta(),
                'vence_resolucion' => Formato::local($e['resolucion']['vence']), 'resolucion' => Formato::local($e['resolucion']['real']),
                'estado_resolucion' => $e['resolucion']['estado']->etiqueta(),
                '_url' => route('mantenimientos.show', $m->id),
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $politicas = SlaMantenimiento::politicas();
        $evaluaciones = $this->consulta($actor, $filtros)->get()->map(fn (Mantenimiento $m) => $this->sla->evaluar($m, $politicas));
        $porcentaje = function (string $fase) use ($evaluaciones): ?string {
            $decididos = $evaluaciones->map(fn ($e) => $e[$fase]['estado'])->filter(fn (EstadoSla $s) => in_array($s, [EstadoSla::Cumplido, EstadoSla::Incumplido], true));

            return $decididos->isEmpty() ? null : number_format($decididos->filter(fn ($s) => $s === EstadoSla::Cumplido)->count() * 100 / $decididos->count(), 2, '.', '');
        };

        return [
            self::total('Correctivos con plazo', $evaluaciones->filter(fn ($e) => $e['politica'] !== null)->count()),
            self::total('Inicio cumplido', $porcentaje('respuesta'), 'porcentaje'),
            self::total('Finalización cumplida', $porcentaje('resolucion'), 'porcentaje'),
            self::total('Abiertos con plazo vencido', $evaluaciones->filter(fn ($e) => $e['resolucion']['real'] === null && $e['estado'] === EstadoSla::Incumplido)->count()),
            self::total('En riesgo', $evaluaciones->filter(fn ($e) => $e['estado'] === EstadoSla::EnRiesgo)->count()),
        ];
    }
}
