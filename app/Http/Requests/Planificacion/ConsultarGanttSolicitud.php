<?php

namespace App\Http\Requests\Planificacion;

use Illuminate\Foundation\Http\FormRequest;

/** Filtros de la cartera Gantt (solo lectura): rango civil de hasta 366 días y proceso opcional. */
class ConsultarGanttSolicitud extends FormRequest
{
    public const DIAS_MAXIMOS = 366;

    public function authorize(): bool
    {
        return true; // La ruta exige can:viewAny de Operacion; el alcance lo aplica la consulta.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'desde' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:2100-12-31', 'after_or_equal:desde'],
            'proceso' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'desde.date_format' => 'Indica la fecha inicial con el formato AAAA-MM-DD.',
            'hasta.date_format' => 'Indica la fecha final con el formato AAAA-MM-DD.',
            'hasta.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
            'desde.after_or_equal' => 'La fecha inicial está fuera del rango admitido.',
            'hasta.before_or_equal' => 'La fecha final está fuera del rango admitido.',
            'proceso.integer' => 'Selecciona un proceso válido.',
        ];
    }
}
