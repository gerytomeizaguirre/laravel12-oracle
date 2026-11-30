<?php

namespace App\Http\Requests\Medicion;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Fase 4 (D-03/D-08): forma de la solicitud. La autorización y la coherencia se comprueban en la acción, con filas bloqueadas. */
class DecidirAlertaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['descartar', 'ticket', 'orden'])],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
            'vinculo_id' => ['nullable', 'required_unless:decision,descartar', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['required' => 'Este dato es obligatorio.', 'date_format' => 'Indica una fecha y hora válidas.', 'uuid' => 'Actualiza la página y vuelve a enviar el formulario.', 'min' => 'El texto es demasiado corto.', 'max' => 'El texto es demasiado largo.', 'required_unless' => 'Indica el número del ticket o de la orden.', 'codigo.regex' => 'El código usa minúsculas, números y guion bajo, y empieza por una letra.'];
    }
}
