<?php

namespace App\Http\Requests\Activos;

use Illuminate\Foundation\Http\FormRequest;

class CorregirIndisponibilidadSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'causa' => ['required', 'string', 'max:500'],
            'programada' => ['required', 'boolean'],
            'motivo' => ['required', 'string', 'max:1000'],
            'revision' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
        ];
    }
}
