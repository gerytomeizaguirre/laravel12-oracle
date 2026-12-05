<?php

namespace App\Http\Requests\Mantenimientos;

use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Prioridad;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Fase 2: edición de la programación; el activo, el tipo, el plan y el responsable no se cambian aquí. */
class ActualizarMantenimientoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('editar', $this->route('mantenimiento')) ?? false;
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'periodicidad' => ['nullable', Rule::enum(PeriodicidadMantenimiento::class)],
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'fecha_fin_programacion' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_programada'],
            'recursos_utilizados' => ['nullable', 'string', 'max:1000'],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            'activo_id' => ['prohibited'], 'tipo' => ['prohibited'], 'catalogo_actividad_id' => ['prohibited'], 'responsable_id' => ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return ['fecha_programada' => 'fecha programada', 'fecha_fin_programacion' => 'fin de la programación', 'recursos_utilizados' => 'recursos previstos'];
    }
}
