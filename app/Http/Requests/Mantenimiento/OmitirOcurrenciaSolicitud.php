<?php

namespace App\Http\Requests\Mantenimiento;

use App\Models\PlanMantenimiento;
use Illuminate\Foundation\Http\FormRequest;

/** M6.2: omitir una ocurrencia pendiente exige la facultad operativa del plan (B-30: Supervisor del proceso) y un motivo. */
class OmitirOcurrenciaSolicitud extends FormRequest
{
    protected $errorBag = 'omitir';

    public function authorize(): bool
    {
        $plan = $this->route('plan');

        return $plan instanceof PlanMantenimiento && $this->user()->can('omitirOcurrencia', $plan);
    }

    public function rules(): array
    {
        return ['motivo' => ['required', 'string', 'min:10', 'max:500']];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica por qué no se ejecutará esta ocurrencia.',
            'motivo.min' => 'Describe el motivo con al menos 10 caracteres.',
            'motivo.max' => 'El motivo no puede superar 500 caracteres.',
        ];
    }
}
