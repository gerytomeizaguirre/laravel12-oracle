<?php

namespace App\Queries\Mantenimiento;

use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Models\OcurrenciaMantenimiento;
use App\Models\PlanMantenimiento;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** M6.1: bitácora de un plan preventivo, con el antes y después de periodicidad, fechas, versión y estado. */
class HistorialPlan
{
    public const ACCIONES = [
        'plan_mantenimiento.creado' => 'Plan registrado',
        'plan_mantenimiento.actualizado' => 'Plan modificado',
        'plan_mantenimiento.activado' => 'Plan activado',
        'plan_mantenimiento.desactivado' => 'Plan desactivado',
        'plan_mantenimiento.ocurrencia_generada' => 'Orden preventiva generada por el programador',
        'plan_mantenimiento.ocurrencia_bloqueada' => 'Ocurrencia bloqueada por configuración faltante',
        'plan_mantenimiento.ocurrencia_fallida' => 'Error controlado al generar (sin orden; se reintentará)',
        'plan_mantenimiento.ocurrencia_vencida' => 'Ocurrencia vencida: pendiente de revisión',
        'plan_mantenimiento.ocurrencia_omitida' => 'Ocurrencia omitida con motivo',
        'plan_mantenimiento.ocurrencia_descartada' => 'Ocurrencia descartada por cambio del plan',
    ];

    private const CAMPOS = [
        'nombre' => 'nombre', 'descripcion' => 'descripción', 'proceso_id' => 'proceso', 'subarea_id' => 'subárea', 'activo_id' => 'activo',
        'catalogo_actividad_id' => 'plantilla', 'version_catalogo_actividad_id' => 'versión de la plantilla', 'responsable_id' => 'responsable',
        'periodicidad' => 'periodicidad', 'tiempo_intervalo' => 'intervalo', 'tiempo_unidad' => 'unidad de tiempo', 'uso_intervalo' => 'intervalo de uso',
        'uso_unidad' => 'unidad de uso', 'combinacion' => 'combinación', 'fecha_inicio' => 'fecha de inicio', 'proxima_fecha' => 'próxima fecha',
        'activo' => 'estado', 'codigo' => 'código',
        'supervisor_id' => 'supervisor de las órdenes', 'ejecutor_id' => 'operador ejecutor', 'prioridad' => 'prioridad', 'plazo_dias' => 'plazo',
        'ocurrencia' => 'ocurrencia', 'operacion_id' => 'orden', 'motivos' => 'motivos', 'motivo_revision' => 'motivo de revisión',
    ];

    public function eventos(PlanMantenimiento $plan): LengthAwarePaginator
    {
        $pagina = DB::table('eventos_auditoria as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'plan_mantenimiento')->where('e.entidad_id', $plan->id)
            ->orderByDesc('e.id')->paginate(10, ['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'u.name as actor'], 'historial');
        $pagina->getCollection()->transform(fn ($e) => (object) [
            'etiqueta' => self::ACCIONES[$e->accion] ?? $e->accion,
            'actor' => $e->actor ?? (str_contains($e->accion, '.ocurrencia_') ? 'Programador automático (sistema)' : null),
            'fecha' => Carbon::parse($e->created_at, 'UTC'),
            'campos' => collect(json_decode($e->campos ?? '[]', true) ?: [])->map(fn ($c) => self::CAMPOS[$c] ?? $c)->implode(', '),
            'detalle' => $this->detalle(json_decode($e->valores ?? 'null', true) ?: [], $e->accion === 'plan_mantenimiento.creado'),
        ]);

        return $pagina;
    }

    /** Antes → después de los valores estructurados (nunca textos libres); al crear, solo los valores iniciales. */
    private function detalle(array $v, bool $alta = false): ?string
    {
        $partes = [];
        $texto = fn ($campo, $valor) => match ($campo) {
            'periodicidad' => Periodicidad::tryFrom((string) $valor)?->etiqueta() ?? '—',
            'tiempo_unidad' => UnidadTiempo::tryFrom((string) $valor)?->etiqueta() ?? '—',
            'fecha_inicio', 'proxima_fecha' => $valor ? Carbon::parse($valor)->format('d/m/Y') : '—',
            default => $valor === null || $valor === '' ? '—' : (string) $valor,
        };
        foreach (['periodicidad' => 'Periodicidad', 'tiempo_intervalo' => 'Intervalo', 'tiempo_unidad' => 'Unidad', 'uso_intervalo' => 'Intervalo de uso',
            'fecha_inicio' => 'Inicio', 'proxima_fecha' => 'Próxima fecha'] as $campo => $etiqueta) {
            if (! isset($v[$campo]) || ! is_array($v[$campo]) || (($v[$campo]['antes'] ?? null) === null && ($v[$campo]['despues'] ?? null) === null)) {
                continue;
            }
            $partes[] = $alta ? $etiqueta.': '.$texto($campo, $v[$campo]['despues'] ?? null)
                : $etiqueta.': '.$texto($campo, $v[$campo]['antes'] ?? null).' → '.$texto($campo, $v[$campo]['despues'] ?? null);
        }
        if (isset($v['fecha_programada']) && is_string($v['fecha_programada'])) {
            array_unshift($partes, 'Fecha programada: '.Carbon::parse($v['fecha_programada'])->format('d/m/Y'));
        }
        if (! empty($v['motivos']) && is_array($v['motivos'])) {
            $partes[] = 'Motivos: '.implode(' ', array_map(fn ($c) => OcurrenciaMantenimiento::MOTIVOS[$c] ?? $c, $v['motivos']));
        }
        if (! $alta && isset($v['version_catalogo_actividad_id']['despues'])) {
            $partes[] = 'Versión de plantilla cambiada (las versiones anteriores se conservan)';
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}
