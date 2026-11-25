<?php

namespace App\Http\Requests\Mantenimiento;

use App\Actions\Mantenimiento\ValidarPlanMantenimiento;
use App\Models\PlanMantenimiento;
use Illuminate\Foundation\Http\FormRequest;

/** M6.1: forma del plan. Alcance, plantilla, responsable y vigencia se validan en GuardarPlanMantenimiento con filas bloqueadas. */
class GuardarPlanSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $plan = $this->route('plan');

        return $plan instanceof PlanMantenimiento
            ? $this->user()->can('update', $plan)
            : $this->user()->can('create', PlanMantenimiento::class);
    }

    protected function prepareForValidation(): void
    {
        $this->replace(ValidarPlanMantenimiento::normalizar($this->all()));
    }

    public function rules(): array
    {
        $plan = $this->route('plan');

        return ValidarPlanMantenimiento::reglas($plan instanceof PlanMantenimiento ? $plan : null, $this->all());
    }

    public function messages(): array
    {
        return ValidarPlanMantenimiento::mensajes();
    }

    public function attributes(): array
    {
        return ['proceso_id' => 'proceso', 'subarea_id' => 'subárea', 'activo_id' => 'activo', 'catalogo_actividad_id' => 'plantilla',
            'responsable_id' => 'responsable', 'fecha_inicio' => 'fecha de inicio', 'tiempo_intervalo' => 'intervalo', 'tiempo_unidad' => 'unidad de tiempo'];
    }
}
