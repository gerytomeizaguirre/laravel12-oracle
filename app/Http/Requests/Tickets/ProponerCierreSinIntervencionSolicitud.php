<?php

namespace App\Http\Requests\Tickets;

use App\Models\Evidencia;
use Illuminate\Foundation\Http\FormRequest;

/** B-20: la facultad y el estado los comprueba ProponerCierreSinIntervencion con el ticket bloqueado. */
class ProponerCierreSinIntervencionSolicitud extends FormRequest
{
    protected $errorBag = 'cierre_sin_intervencion';

    public function authorize(): bool
    {
        return $this->user()?->can('view', $this->route('ticket')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['motivo', 'comprobacion'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:10', 'max:5000'],
            'comprobacion' => ['required', 'string', 'min:10', 'max:2000'],
            // Pertenencia al ticket comprobada en la acción; se exige al menos una evidencia (citada o nueva).
            'evidencias' => ['nullable', 'array', 'max:20'],
            'evidencias.*' => ['integer', 'min:1', 'distinct'],
            'archivo' => ['nullable', 'file', 'extensions:'.implode(',', Evidencia::EXTENSIONES),
                'mimes:'.implode(',', Evidencia::EXTENSIONES), 'mimetypes:'.implode(',', Evidencia::MIMES),
                'max:'.Evidencia::TAMANO_MAXIMO_KB],
            'ticket_id' => ['prohibited'], 'propuesta_por_id' => ['prohibited'], 'estado' => ['prohibited'],
            'sin_intervencion' => ['prohibited'], 'responsable_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica por qué el ticket no requiere intervención técnica.',
            'motivo.min' => 'Explica el motivo con al menos 10 caracteres.',
            'comprobacion.required' => 'Describe la comprobación realizada.',
            'comprobacion.min' => 'Describe la comprobación con al menos 10 caracteres.',
            'evidencias.max' => 'Cita como máximo 20 evidencias.',
            'archivo.extensions' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimes' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimetypes' => 'El contenido no corresponde a un JPG, PNG o PDF.',
            'archivo.max' => 'El archivo no debe superar 10 MB.',
        ];
    }
}
