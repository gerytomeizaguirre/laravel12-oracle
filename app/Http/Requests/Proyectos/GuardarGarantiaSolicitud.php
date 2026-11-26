<?php

namespace App\Http\Requests\Proyectos;

use App\Models\GarantiaContrato;
use Illuminate\Foundation\Http\FormRequest;

/** M8.4: alta (token) o edición versionada (versión y motivo) de una garantía contractual. Autoriza la acción. */
class GuardarGarantiaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $garantia = $this->route('garantia');

        return $garantia === null
            ? $this->user()->can('create', [GarantiaContrato::class, $this->route('contrato')])
            : $this->user()->can('update', $garantia);
    }

    public function rules(): array
    {
        $edicion = $this->route('garantia') !== null;

        return [
            'tipo' => ['required', 'string', 'min:3', 'max:150'],
            'cobertura' => ['required', 'string', 'min:10', 'max:10000'],
            'condiciones' => ['nullable', 'string', 'max:10000'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_vencimiento' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'token_envio' => $edicion ? ['prohibited'] : ['required', 'uuid'],
            'version' => $edicion ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'motivo' => $edicion ? ['required', 'string', 'min:5', 'max:1000'] : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'tipo.required' => 'Describe el tipo de garantía tal como figura en el documento.',
            'cobertura.required' => 'Describe la cobertura de la garantía.',
            'cobertura.min' => 'Describe la cobertura con al menos 10 caracteres.',
            'fecha_inicio.required' => 'Indica la fecha de inicio documentada.',
            'fecha_vencimiento.required' => 'Indica la fecha de vencimiento documentada.',
            'fecha_vencimiento.after_or_equal' => 'El vencimiento no puede ser anterior al inicio.',
            'motivo.required' => 'Indica el motivo del cambio.',
        ];
    }
}
