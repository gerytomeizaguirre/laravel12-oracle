<?php

namespace App\Http\Requests\Mantenimientos;

use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Prioridad;
use App\Enums\TipoMantenimiento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarMantenimientoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'activo_id' => ['required', 'integer', 'min:1'],
            'tipo' => ['required', Rule::enum(TipoMantenimiento::class)],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'catalogo_actividad_id' => ['nullable', 'integer', 'min:1'],
            'periodicidad' => ['required_if:tipo,preventivo', 'nullable', Rule::enum(PeriodicidadMantenimiento::class)],
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'fecha_fin_programacion' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_programada'],
            'responsable_id' => ['nullable', 'integer', 'min:1'],
            'recursos_utilizados' => ['nullable', 'string', 'max:1000'],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
        ];
    }

    public function attributes(): array
    {
        return ['activo_id' => 'activo', 'fecha_programada' => 'fecha programada', 'fecha_fin_programacion' => 'fin de la programación',
            'catalogo_actividad_id' => 'plan de ejecución', 'responsable_id' => 'responsable'];
    }
}
