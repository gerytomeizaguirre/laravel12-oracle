<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Activos\ValidarActivo;
use App\Actions\Catalogo\ValidarPlantilla;
use App\Enums\Periodicidad;
use App\Enums\Prioridad;
use App\Models\PlanMantenimiento;
use Illuminate\Validation\Rule;

/**
 * M6.1: reglas de forma de un plan preventivo, compartidas por el Form Request y la acción. La periodicidad usa
 * las mismas reglas estructuradas de F1.3 (ValidarPlantilla), salvo «bajo demanda», que no es preventiva. La
 * coherencia del alcance, la aplicabilidad de la plantilla y el responsable se comprueban en GuardarPlanMantenimiento.
 */
class ValidarPlanMantenimiento
{
    private const CAMPOS_PERIODICIDAD = ['periodicidad', 'tiempo_unidad', 'tiempo_intervalo', 'uso_unidad', 'uso_intervalo', 'combinacion'];

    public static function normalizar(array $datos): array
    {
        $normalizados = ValidarPlantilla::normalizar($datos);
        foreach (['subarea_id', 'activo_id', 'medidor_id', 'supervisor_id', 'ejecutor_id', 'prioridad', 'plazo_dias'] as $campo) {
            if (array_key_exists($campo, $normalizados) && ($normalizados[$campo] === '' || $normalizados[$campo] === null)) {
                $normalizados[$campo] = null;
            }
        }

        return $normalizados;
    }

    public static function reglas(?PlanMantenimiento $actual, array $datos): array
    {
        $periodicidad = array_intersect_key(ValidarPlantilla::reglasPlantilla(null, $datos), array_flip(self::CAMPOS_PERIODICIDAD));
        $periodicidad['periodicidad'] = ['required', Rule::enum(Periodicidad::class)->except([Periodicidad::BajoDemanda])];

        return [
            'codigo' => $actual ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:'.ValidarActivo::PATRON_CODIGO,
                Rule::unique('planes_mantenimiento', 'codigo')],
            'activo' => $actual ? ['prohibited'] : ['required', 'boolean'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            // Fase 4 (D-08): medidor de uso del activo; la coherencia se comprueba con filas bloqueadas en la acción.
            'medidor_id' => ['nullable', 'integer', 'min:1'],
            'catalogo_actividad_id' => ['required', 'integer', 'min:1'],
            'responsable_id' => ['required', 'integer', 'min:1'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            // Con la misma plantilla, se conserva la versión fijada salvo que se pida explícitamente la vigente.
            'actualizar_version' => ['nullable', 'boolean'],
            // M6.2: configuración de generación, opcional (sin ella el plan no genera órdenes, nunca se deduce).
            'supervisor_id' => ['nullable', 'integer', 'min:1'],
            'ejecutor_id' => ['nullable', 'integer', 'min:1'],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            'plazo_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
            ...$periodicidad,
            'id' => ['prohibited'], 'version_catalogo_actividad_id' => ['prohibited'], 'proxima_fecha' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
        ];
    }

    public static function mensajes(): array
    {
        return ValidarPlantilla::mensajes() + [
            'periodicidad.enum' => 'Elige una periodicidad preventiva: por tiempo, por uso o combinada. «Bajo demanda» no programa mantenimientos.',
            'activo.prohibited' => 'Utiliza las acciones Activar o Desactivar.',
            'codigo.prohibited' => 'El código del plan es permanente y no se puede modificar.',
            'fecha_inicio.date_format' => 'Indica una fecha válida.',
            'proceso_id.required' => 'Selecciona el proceso.',
            'catalogo_actividad_id.required' => 'Selecciona la plantilla del catálogo.',
            'responsable_id.required' => 'Selecciona el responsable.',
            'prioridad.enum' => 'Elige una prioridad válida.',
            'plazo_dias.integer' => 'Indica el plazo en días enteros.',
            'plazo_dias.min' => 'El plazo no puede ser negativo.',
            'plazo_dias.max' => 'El plazo no puede superar 365 días.',
        ];
    }
}
