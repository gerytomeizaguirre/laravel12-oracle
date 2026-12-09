<?php

namespace App\Http\Requests\Mantenimientos;

use App\Enums\DisparadorMantenimiento;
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
            // Plan v4: con disparador solo por uso no hay periodicidad de calendario.
            'periodicidad' => [Rule::requiredIf(fn () => $this->input('tipo') === 'preventivo' && $this->input('disparador') !== 'uso'), 'nullable', Rule::enum(PeriodicidadMantenimiento::class)],
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'fecha_fin_programacion' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_programada'],
            'responsable_id' => ['nullable', 'integer', 'min:1'],
            'recursos_utilizados' => ['nullable', 'string', 'max:1000'],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            // Plan v4: qué dispara el preventivo (tiempo, uso medido o lo que ocurra primero), días de la semana y período de la matriz.
            'disparador' => ['nullable', Rule::enum(DisparadorMantenimiento::class)],
            'dias_semana' => ['nullable', 'required_if:periodicidad,dias_semana', 'array', 'max:7'],
            'dias_semana.*' => ['integer', 'between:1,7'],
            'medidor_id' => ['nullable', 'required_if:disparador,uso,tiempo_o_uso', 'integer', 'min:1'],
            'intervalo_uso' => ['nullable', 'required_if:disparador,uso,tiempo_o_uso', 'numeric', 'gt:0', 'max:999999999'],
            'periodo_texto' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'dias_semana.required_if' => 'Elige al menos un día de la semana.',
            'medidor_id.required_if' => 'Elige el medidor de uso del activo (horómetro, odómetro u otro).',
            'intervalo_uso.required_if' => 'Indica cada cuánto uso se hace el mantenimiento (por ejemplo, 250 horas o 5000 km).',
            'intervalo_uso.gt' => 'El intervalo de uso debe ser mayor que cero.',
        ];
    }

    public function attributes(): array
    {
        return ['activo_id' => 'activo', 'fecha_programada' => 'fecha programada', 'fecha_fin_programacion' => 'fin de la programación',
            'responsable_id' => 'responsable'];
    }
}
