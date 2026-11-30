<?php

namespace App\Http\Requests\Qr;

use Illuminate\Foundation\Http\FormRequest;

/** Alternativa manual al QR (RF-108): código TAG del activo o recurso, o el identificador/URL impreso en la etiqueta. */
class BuscarCodigoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true; // El resultado lo decide la Policy de la ficha encontrada.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['codigo' => ['required', 'string', 'max:255']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['codigo.required' => 'Escribe el código impreso en la etiqueta o el código del equipo.'];
    }
}
