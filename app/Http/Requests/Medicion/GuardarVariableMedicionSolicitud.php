<?php

namespace App\Http\Requests\Medicion;

use App\Enums\TipoVariableMedicion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Fase 4 (D-03/D-08): forma de la solicitud. La autorización y la coherencia se comprueban en la acción, con filas bloqueadas. */
class GuardarVariableMedicionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'codigo' => [$this->isMethod('post') ? 'required' : 'prohibited', 'string', 'min:2', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/'],
            'nombre' => ['required', 'string', 'min:2', 'max:80'],
            'unidad' => ['required', 'string', 'min:1', 'max:20'],
            'tipo' => ['required', Rule::enum(TipoVariableMedicion::class)],
            'decimales' => ['required', 'integer', 'min:0', 'max:3'],
            'descripcion' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['required' => 'Este dato es obligatorio.', 'date_format' => 'Indica una fecha y hora válidas.', 'uuid' => 'Actualiza la página y vuelve a enviar el formulario.', 'min' => 'El texto es demasiado corto.', 'max' => 'El texto es demasiado largo.', 'required_unless' => 'Indica el número del ticket o de la orden.', 'codigo.regex' => 'El código usa minúsculas, números y guion bajo, y empieza por una letra.'];
    }
}
