<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoSla;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\SlaTicket;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Plazos de atención (SLA, D-34 provisional): cumplimiento de respuesta y resolución de los tickets clasificados
 * visibles (Ticket::visiblePara) registrados en el período. Usa SlaTicket, igual que la ficha y la bandeja.
 */
class ReporteSla extends ReporteConsulta
{
    public function __construct(private SlaTicket $sla) {}

    public function clave(): string
    {
        return 'sla';
    }

    public function titulo(): string
    {
        return 'Cumplimiento de plazos (SLA)';
    }

    public function descripcion(): string
    {
        return 'Respuesta y resolución de cada ticket clasificado frente a los plazos de su prioridad.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Ticket::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso'];
    }

    public function fechas(): array
    {
        return ['registro' => ['etiqueta' => 'Registro del ticket', 'descripcion' => 'Tickets registrados en el período (hora de America/Tegucigalpa).',
            'aclaracion' => 'situación de los plazos a la fecha de generación']];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Ticket', 'codigo', 16), new Columna('titulo', 'Título', 'texto', 28), new Columna('proceso', 'Proceso', 'codigo', 12),
            new Columna('prioridad', 'Prioridad', 'texto', 10), new Columna('registro', 'Registro', 'fecha_hora', 16),
            new Columna('vence_respuesta', 'Vence respuesta', 'fecha_hora', 16), new Columna('respuesta', 'Primera atención', 'fecha_hora', 16),
            new Columna('estado_respuesta', 'Respuesta', 'texto', 12),
            new Columna('vence_resolucion', 'Vence resolución', 'fecha_hora', 16), new Columna('resolucion', 'Resolución', 'fecha_hora', 16),
            new Columna('estado_resolucion', 'Resolución SLA', 'texto', 14),
        ];
    }

    public function notas(): array
    {
        return [
            'Plazos provisionales (D-34), en horas naturales desde el registro. Cada ticket usa la versión vigente cuando se fijó su prioridad.',
            'Resolución: propuesta verificada conforme; «por verificar» si la propuesta espera la verificación del solicitante.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Ticket::query()->visiblePara($actor)->whereNotNull('tickets.prioridad')->whereNotNull('tickets.clasificado_at')
            ->when($filtros->proceso, fn (Builder $q) => $q->where('tickets.proceso_id', $filtros->proceso->id))
            ->when($filtros->area, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)))
            ->orderBy('tickets.created_at')->orderBy('tickets.id');

        return self::rango($consulta, 'tickets.created_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['proceso:id,codigo', ...CiclosTicket::RELACIONES]);
        $politicas = SlaTicket::politicas();

        return $modelos->map(function (Ticket $t) use ($politicas) {
            $e = $this->sla->evaluar($t, $politicas);

            return array_filter([
                'codigo' => $t->codigo, 'titulo' => $t->titulo, 'proceso' => $t->proceso?->codigo, 'prioridad' => $t->prioridad?->etiqueta(),
                'registro' => Formato::local($t->created_at),
                'vence_respuesta' => Formato::local($e['respuesta']['vence']), 'respuesta' => Formato::local($e['respuesta']['real']),
                'estado_respuesta' => $e['respuesta']['estado']->etiqueta(),
                'vence_resolucion' => Formato::local($e['resolucion']['vence']), 'resolucion' => Formato::local($e['resolucion']['real']),
                'estado_resolucion' => $e['resolucion']['estado']->etiqueta().($e['resolucion']['por_verificar'] ? ' (por verificar)' : ''),
                '_url' => route('tickets.show', $t->id),
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $tickets = $this->consulta($actor, $filtros)->with(CiclosTicket::RELACIONES)->get();
        $politicas = SlaTicket::politicas();
        $evaluaciones = $tickets->map(fn (Ticket $t) => $this->sla->evaluar($t, $politicas));
        $porcentaje = function (string $fase) use ($evaluaciones): ?string {
            $decididos = $evaluaciones->map(fn ($e) => $e[$fase]['estado'])->filter(fn (EstadoSla $s) => in_array($s, [EstadoSla::Cumplido, EstadoSla::Incumplido], true));

            return $decididos->isEmpty() ? null : number_format($decididos->filter(fn ($s) => $s === EstadoSla::Cumplido)->count() * 100 / $decididos->count(), 2, '.', '');
        };

        return [
            self::total('Tickets con plazo', $evaluaciones->filter(fn ($e) => $e['politica'] !== null)->count()),
            self::total('Respuesta cumplida', $porcentaje('respuesta'), 'porcentaje'),
            self::total('Resolución cumplida', $porcentaje('resolucion'), 'porcentaje'),
            self::total('Abiertos con plazo vencido', $evaluaciones->filter(fn ($e) => $e['resolucion']['real'] === null && $e['estado'] === EstadoSla::Incumplido)->count()),
            self::total('En riesgo', $evaluaciones->filter(fn ($e) => $e['estado'] === EstadoSla::EnRiesgo)->count()),
        ];
    }
}
