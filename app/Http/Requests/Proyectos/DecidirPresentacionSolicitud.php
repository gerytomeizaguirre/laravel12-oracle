<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\ResultadoVerificacionEntregable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M8.4: decisión de verificación. Conforme exige el resultado verificado; devuelta, motivo y aspectos a corregir. */
class DecidirPresentacionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('verificar', $this->route('entregable'));
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'decision' => ['required', Rule::enum(ResultadoVerificacionEntregable::class)],
            'resultado' => ['required_if:decision,conforme', 'prohibited_unless:decision,conforme', 'nullable', 'string', 'min:10', 'max:5000'],
            'motivo' => ['required_if:decision,devuelta', 'prohibited_unless:decision,devuelta', 'nullable', 'string', 'min:5', 'max:2000'],
            'correcciones' => ['required_if:decision,devuelta', 'prohibited_unless:decision,devuelta', 'nullable', 'string', 'min:10', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'decision.required' => 'Elige si la presentación es conforme o se devuelve para corrección.',
            'resultado.required_if' => 'Registra qué comprobaste frente al criterio de aceptación.',
            'resultado.prohibited_unless' => 'El resultado verificado solo se registra en una decisión conforme.',
            'motivo.required_if' => 'Indica el motivo de la devolución.',
            'motivo.prohibited_unless' => 'El motivo solo se registra al devolver.',
            'correcciones.required_if' => 'Detalla los aspectos que deben corregirse.',
            'correcciones.prohibited_unless' => 'Los aspectos a corregir solo se registran al devolver.',
        ];
    }
}
