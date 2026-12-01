<?php

namespace App\Http\Requests\Activos;

use Illuminate\Foundation\Http\FormRequest;

class AbrirIndisponibilidadSolicitud extends FormRequest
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
            'token_apertura' => ['required', 'uuid'],
        ];
    }
}
