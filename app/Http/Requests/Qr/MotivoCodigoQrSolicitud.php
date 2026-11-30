<?php

namespace App\Http\Requests\Qr;

use Illuminate\Foundation\Http\FormRequest;

/** Motivo de regeneración (opcional en la primera generación; la acción lo exige si existe un QR vigente) o invalidación. */
class MotivoCodigoQrSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true; // GestionCodigosQr vuelve a autorizar con la ficha bloqueada.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $obligatorio = $this->routeIs('qr.*.invalidar') ? 'required' : 'nullable';

        return ['motivo' => [$obligatorio, 'string', 'min:5', 'max:500']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica el motivo de la invalidación.',
            'motivo.min' => 'Describe el motivo con al menos 5 caracteres.',
            'motivo.max' => 'El motivo admite como máximo 500 caracteres.',
        ];
    }
}
