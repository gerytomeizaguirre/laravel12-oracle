<?php

namespace App\Http\Requests\Mantenimiento;

use App\Enums\ResultadoIntervencion;
use App\Enums\TipoIntervencion;
use App\Models\Operacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M6.3: forma de los datos de una intervención. Las relaciones (activo de la orden, ejecutor, tipo según el origen,
 * estado y autorización) se validan en GuardarIntervencion con la orden bloqueada.
 */
class GuardarIntervencionSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['activo_id', 'indisponibilidad_minutos', 'falla_detectada', 'observaciones', 'recomendaciones', 'lectura_valor', 'lectura_medido_at'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
    }

    /** Participar en el trabajo de la orden; el estado se explica en la acción en lugar de responder 403. */
    public function authorize(): bool
    {
        $operacion = $this->route('operacion');

        return $operacion instanceof Operacion && $this->user()->can('participaEnIntervencion', $operacion);
    }

    public function rules(): array
    {
        $correccion = $this->isMethod('PUT');

        return [
            'tipo' => ['required', 'string', Rule::enum(TipoIntervencion::class)],
            'resultado' => ['required', 'string', Rule::enum(ResultadoIntervencion::class)],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'ejecutor_id' => ['required', 'integer', 'min:1'],
            'inicio_real' => ['required', 'date_format:Y-m-d\TH:i'],
            'fin_real' => ['required', 'date_format:Y-m-d\TH:i'],
            'indisponibilidad_minutos' => ['nullable', 'integer', 'min:0', 'max:525600'],
            // M6.4: obligatoria en órdenes correctivas (lo exige GuardarIntervencion, que conoce el origen).
            'falla_detectada' => ['nullable', 'string', 'min:10', 'max:5000'],
            'diagnostico' => ['required', 'string', 'min:10', 'max:5000'],
            'trabajo_realizado' => ['required', 'string', 'min:10', 'max:5000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'recomendaciones' => ['nullable', 'string', 'max:2000'],
            // Fase 4 (D-08): lectura del medidor del plan por uso; su obligatoriedad y coherencia las comprueba la acción.
            'lectura_valor' => ['nullable', 'string', 'max:20'],
            'lectura_medido_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'revision' => $correccion ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'motivo' => $correccion ? ['required', 'string', 'min:10', 'max:500'] : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'tipo.required' => 'Indica el tipo de mantenimiento.',
            'resultado.required' => 'Indica el resultado de la intervención.',
            'ejecutor_id.required' => 'Indica el responsable de ejecución.',
            'lectura_medido_at.date_format' => 'La medición debe tener fecha y hora válidas.',
            'inicio_real.required' => 'Indica el inicio real.',
            'inicio_real.date_format' => 'El inicio real debe tener fecha y hora válidas.',
            'fin_real.required' => 'Indica la finalización real.',
            'fin_real.date_format' => 'La finalización real debe tener fecha y hora válidas.',
            'indisponibilidad_minutos.integer' => 'La indisponibilidad se indica en minutos enteros.',
            'indisponibilidad_minutos.min' => 'La indisponibilidad no puede ser negativa.',
            'indisponibilidad_minutos.max' => 'La indisponibilidad no puede superar un año (525 600 minutos).',
            'falla_detectada.min' => 'Describe la falla detectada con al menos 10 caracteres.',
            'diagnostico.required' => 'Describe el diagnóstico técnico.',
            'diagnostico.min' => 'Describe el diagnóstico con al menos 10 caracteres.',
            'trabajo_realizado.required' => 'Describe el trabajo realizado.',
            'trabajo_realizado.min' => 'Describe el trabajo realizado con al menos 10 caracteres.',
            'motivo.required' => 'Indica el motivo de la corrección.',
            'motivo.min' => 'Describe el motivo de la corrección con al menos 10 caracteres.',
            'motivo.max' => 'El motivo no puede superar 500 caracteres.',
        ];
    }

    public function attributes(): array
    {
        return ['falla_detectada' => 'falla detectada', 'diagnostico' => 'diagnóstico', 'trabajo_realizado' => 'trabajo realizado', 'observaciones' => 'observaciones',
            'recomendaciones' => 'recomendaciones'];
    }
}
