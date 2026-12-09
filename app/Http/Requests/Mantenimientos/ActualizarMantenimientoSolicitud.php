<?php

namespace App\Http\Requests\Mantenimientos;

use App\Enums\DisparadorMantenimiento;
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
            // Plan v4: qué dispara el preventivo (tiempo, uso medido o lo que ocurra primero), días de la semana y período de la matriz.
            'disparador' => ['nullable', Rule::enum(DisparadorMantenimiento::class)],
            'dias_semana' => ['nullable', 'required_if:periodicidad,dias_semana', 'array', 'max:7'],
            'dias_semana.*' => ['integer', 'between:1,7'],
            'medidor_id' => ['nullable', 'required_if:disparador,uso,tiempo_o_uso', 'integer', 'min:1'],
            'intervalo_uso' => ['nullable', 'required_if:disparador,uso,tiempo_o_uso', 'numeric', 'gt:0', 'max:999999999'],
            'periodo_texto' => ['nullable', 'string', 'max:120'],
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'fecha_fin_programacion' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_programada'],
            'recursos_utilizados' => ['nullable', 'string', 'max:1000'],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            'activo_id' => ['prohibited'], 'tipo' => ['prohibited'], 'responsable_id' => ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return ['fecha_programada' => 'fecha programada', 'fecha_fin_programacion' => 'fin de la programación', 'recursos_utilizados' => 'recursos previstos'];
    }
}
