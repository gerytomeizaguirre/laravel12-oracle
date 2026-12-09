<?php

namespace App\Http\Requests\Mantenimientos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta de una tarea de mantenimiento desde «Tareas» (las de proyectos de infraestructura se crean en la ficha del
 * proyecto). El mantenimiento y el responsable se autorizan al guardar.
 */
class GuardarTareaTrabajoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->puedeAcceder() ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('descripcion'))) {
            $this->merge(['descripcion' => trim($this->input('descripcion'))]);
        }
        foreach (['periodo_texto'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        if (is_string($this->input('costo_contratacion'))) {
            $this->merge(['costo_contratacion' => str_replace([',', ' '], '', trim($this->input('costo_contratacion')))]);
        }
    }

    /** Plan v4: reglas de quién ejecuta la tarea (personal interno o empresa externa), compartidas con la edición. */
    public static function reglasEjecucion(): array
    {
        return [
            'ejecutor' => ['nullable', Rule::in(['propio', 'contratista'])],
            'contratista_id' => ['nullable', 'required_if:ejecutor,contratista', 'integer', 'min:1'],
            'costo_contratacion' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'periodo_texto' => ['nullable', 'string', 'max:120'],
        ];
    }

    public static function mensajesEjecucion(): array
    {
        return [
            'contratista_id.required_if' => 'Selecciona la empresa externa que ejecuta la tarea.',
            'costo_contratacion.numeric' => 'Escribe el monto de contratación como un número (por ejemplo 2500 o 2500.50).',
            'costo_contratacion.min' => 'El monto de contratación no puede ser negativo.',
        ];
    }

    public function rules(): array
    {
        return [
            'pertenece_a' => ['nullable', Rule::in(['mantenimiento'])],
            'mantenimiento_id' => ['required', 'integer', 'min:1'],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            // Plan v4: el responsable puede quedar «Sin asignar» (la matriz lo deja en blanco hasta asignarlo).
            'responsable_id' => ['nullable', 'integer', 'min:1'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            ...self::reglasEjecucion(),
        ];
    }

    public function messages(): array
    {
        return [
            'mantenimiento_id.required' => 'Selecciona el mantenimiento al que pertenece la tarea.',
            'descripcion.required' => 'Escribe qué hay que hacer.',
            'fecha_prevista.required' => 'Indica la fecha prevista.',
            ...self::mensajesEjecucion(),
        ];
    }

    public function attributes(): array
    {
        return ['descripcion' => 'tarea', 'responsable_id' => 'responsable', 'fecha_prevista' => 'fecha prevista',
            'contratista_id' => 'empresa externa', 'costo_contratacion' => 'monto de contratación', 'periodo_texto' => 'período'];
    }
}
