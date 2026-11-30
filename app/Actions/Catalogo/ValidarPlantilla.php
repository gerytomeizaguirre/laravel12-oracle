<?php

namespace App\Actions\Catalogo;

use App\Actions\Activos\ValidarActivo;
use App\Enums\CombinacionPeriodicidad;
use App\Enums\NivelAplicacion;
use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Models\CatalogoActividad;
use App\Queries\Medicion\CatalogoVariables;
use App\Support\Medicion\UnidadUso;
use Illuminate\Validation\Rule;

/**
 * Reglas de forma del catálogo M4, compartidas por los Form Requests y las acciones. La coherencia
 * de la aplicabilidad (proceso, subárea, tipo, activo) se comprueba en la acción con filas bloqueadas.
 */
class ValidarPlantilla
{
    public const MAX_CRITERIOS = 30;

    /**
     * Recorta textos, pone en mayúsculas el código, descarta filas de criterios vacías y anula los
     * campos de periodicidad que no corresponden al tipo elegido (un campo oculto nunca se guarda).
     */
    public static function normalizar(array $datos): array
    {
        foreach (['codigo', 'nombre', 'descripcion', 'objetivo', 'indicaciones', 'evidencia_detalle'] as $campo) {
            if (isset($datos[$campo]) && is_string($datos[$campo])) {
                $datos[$campo] = trim($datos[$campo]);
                if ($datos[$campo] === '' && $campo !== 'codigo' && $campo !== 'nombre') {
                    $datos[$campo] = null;
                }
            }
        }
        if (isset($datos['codigo']) && is_string($datos['codigo'])) {
            $datos['codigo'] = strtoupper($datos['codigo']);
        }
        $datos['evidencia_requerida'] ??= '0';
        if (! filter_var($datos['evidencia_requerida'], FILTER_VALIDATE_BOOLEAN)) {
            $datos['evidencia_detalle'] = null;
        }
        $periodicidad = is_string($datos['periodicidad'] ?? null) ? Periodicidad::tryFrom($datos['periodicidad']) : null;
        if ($periodicidad) {
            if (! $periodicidad->usaTiempo()) {
                $datos['tiempo_unidad'] = $datos['tiempo_intervalo'] = null;
            }
            if (! $periodicidad->usaUso()) {
                $datos['uso_unidad'] = $datos['uso_intervalo'] = null;
            }
            if ($periodicidad !== Periodicidad::TiempoYUso) {
                $datos['combinacion'] = null;
            }
        }
        foreach (['tiempo_intervalo', 'uso_intervalo'] as $campo) {
            if (isset($datos[$campo]) && is_string($datos[$campo])) {
                $datos[$campo] = trim($datos[$campo]) === '' ? null : trim($datos[$campo]);
            }
        }
        if (isset($datos['criterios']) && is_array($datos['criterios'])) {
            $criterios = [];
            foreach ($datos['criterios'] as $fila) {
                // ConvertEmptyStringsToNull ya puede haber convertido una fila vacía en null.
                if (is_array($fila) && (($fila['descripcion'] ?? null) === null || is_string($fila['descripcion']))) {
                    $fila['descripcion'] = trim((string) ($fila['descripcion'] ?? ''));
                    if ($fila['descripcion'] === '') {
                        continue;
                    }
                }
                $criterios[] = $fila;
            }
            $datos['criterios'] = $criterios;
        }

        return $datos;
    }

    public static function reglasPlantilla(?CatalogoActividad $actual, array $datos): array
    {
        $tiempo = is_string($datos['tiempo_unidad'] ?? null) ? UnidadTiempo::tryFrom($datos['tiempo_unidad']) : null;

        return [
            'codigo' => $actual ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:'.ValidarActivo::PATRON_CODIGO,
                Rule::unique('catalogo_actividades', 'codigo')],
            'activo' => $actual ? ['prohibited'] : ['required', 'boolean'],
            // Versión sobre la que se editó: si otra persona publicó una versión después, se rechaza.
            'version_base' => $actual ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'objetivo' => ['nullable', 'string', 'max:1000'],
            'indicaciones' => ['nullable', 'string', 'max:5000'],
            'evidencia_requerida' => ['required', 'boolean'],
            'evidencia_detalle' => ['nullable', 'string', 'max:500'],
            'periodicidad' => ['required', Rule::enum(Periodicidad::class)],
            'tiempo_unidad' => ['nullable', 'required_if:periodicidad,tiempo,tiempo_y_uso', Rule::enum(UnidadTiempo::class)],
            'tiempo_intervalo' => ['nullable', 'required_if:periodicidad,tiempo,tiempo_y_uso', 'integer', 'min:1',
                'max:'.($tiempo?->maximo() ?? UnidadTiempo::Dias->maximo())],
            // D-03 §2.2: solo variables de uso acumulado activas del catálogo (conserva el código horas_funcionamiento).
            'uso_unidad' => ['nullable', 'required_if:periodicidad,uso,tiempo_y_uso', Rule::in(app(CatalogoVariables::class)->codigosUsoActivos())],
            'uso_intervalo' => ['nullable', 'required_if:periodicidad,uso,tiempo_y_uso', 'integer', 'min:1',
                'max:'.UnidadUso::MAXIMO],
            // Sin valor por defecto: una combinación tiempo + uso exige elegir su significado (D-08).
            'combinacion' => ['nullable', 'required_if:periodicidad,tiempo_y_uso', Rule::enum(CombinacionPeriodicidad::class)],
            'criterios' => ['required', 'array', 'min:1', 'max:'.self::MAX_CRITERIOS],
            'criterios.*' => ['array:descripcion,obligatorio'],
            'criterios.*.descripcion' => ['required', 'string', 'max:500', 'distinct:ignore_case'],
            'criterios.*.obligatorio' => ['required', 'boolean'],
            'id' => ['prohibited'], 'numero' => ['prohibited'], 'creado_por_id' => ['prohibited'],
            'catalogo_actividad_id' => ['prohibited'], 'aplicaciones' => ['prohibited'],
        ];
    }

    public static function reglasAplicacion(): array
    {
        $soloPara = fn (NivelAplicacion $nivel) => ['nullable', 'required_if:nivel,'.$nivel->value,
            'prohibited_unless:nivel,'.$nivel->value, 'integer', 'min:1'];

        return [
            'nivel' => ['required', Rule::enum(NivelAplicacion::class)],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => $soloPara(NivelAplicacion::Subarea),
            'tipo_activo_id' => $soloPara(NivelAplicacion::TipoActivo),
            'activo_id' => $soloPara(NivelAplicacion::Activo),
            'clave_alcance' => ['prohibited'], 'catalogo_actividad_id' => ['prohibited'], 'activo' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
        ];
    }

    public static function mensajes(): array
    {
        return [
            'codigo.regex' => 'Usa letras sin tilde, números y guiones intermedios. El código se guarda en mayúsculas.',
            'codigo.prohibited' => 'El código es permanente y no se puede modificar.',
            'activo.prohibited' => 'Utiliza las acciones Activar o Desactivar.',
            'tiempo_intervalo.required_if' => 'Indica cada cuántos días, semanas, meses o años se repite.',
            'tiempo_unidad.required_if' => 'Elige la unidad de tiempo.',
            'uso_intervalo.required_if' => 'Indica cada cuántas unidades de uso se repite.',
            'uso_unidad.in' => 'Elige una variable de uso acumulado activa del catálogo de medición.',
            'uso_unidad.required_if' => 'Elige la unidad de uso.',
            'tiempo_intervalo.integer' => 'El intervalo debe ser un número entero positivo.',
            'tiempo_intervalo.min' => 'El intervalo debe ser un número entero positivo.',
            'uso_intervalo.integer' => 'El intervalo debe ser un número entero positivo.',
            'uso_intervalo.min' => 'El intervalo debe ser un número entero positivo.',
            'combinacion.required_if' => 'Elige cómo se combinan tiempo y uso: el sistema no asume ninguna opción.',
            'criterios.required' => 'Define al menos un criterio de cumplimiento.',
            'criterios.min' => 'Define al menos un criterio de cumplimiento.',
            'criterios.max' => 'Se admiten hasta '.self::MAX_CRITERIOS.' criterios por versión.',
            'criterios.*.descripcion.distinct' => 'Hay criterios repetidos.',
            'criterios.*.descripcion.max' => 'Cada criterio admite hasta 500 caracteres.',
            'subarea_id.prohibited_unless' => 'La subárea solo corresponde al nivel «Subárea».',
            'tipo_activo_id.prohibited_unless' => 'El tipo de activo solo corresponde al nivel «Tipo de activo».',
            'activo_id.prohibited_unless' => 'El activo solo corresponde al nivel «Activo individual».',
            'subarea_id.required_if' => 'Selecciona la subárea.',
            'tipo_activo_id.required_if' => 'Selecciona el tipo de activo.',
            'activo_id.required_if' => 'Selecciona el activo.',
        ];
    }
}
