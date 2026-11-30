<?php

namespace App\Http\Requests\Medicion;

use Illuminate\Foundation\Http\FormRequest;

/** Fase 4 (D-03/D-08): forma de la solicitud. La autorización y la coherencia se comprueban en la acción, con filas bloqueadas. */
class SustituirMedidorSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lectura_final' => ['required', 'string', 'max:20'],
            'medido_final_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'nombre_nuevo' => ['nullable', 'string', 'max:80'],
            'lectura_inicial' => ['required', 'string', 'max:20'],
            'instalado_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['required' => 'Este dato es obligatorio.', 'date_format' => 'Indica una fecha y hora válidas.', 'uuid' => 'Actualiza la página y vuelve a enviar el formulario.', 'min' => 'El texto es demasiado corto.', 'max' => 'El texto es demasiado largo.', 'required_unless' => 'Indica el número del ticket o de la orden.', 'codigo.regex' => 'El código usa minúsculas, números y guion bajo, y empieza por una letra.'];
    }
}
