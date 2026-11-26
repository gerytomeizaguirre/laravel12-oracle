<?php

namespace App\Http\Requests\Proyectos;

use App\Support\ArchivosPrivados;
use Illuminate\Foundation\Http\FormRequest;

/** M8.4: documento privado de una garantía, ligado a la versión vigente que se muestra en la ficha. */
class DocumentoGarantiaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('documentar', $this->route('garantia'));
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'archivo' => ['required', ...ArchivosPrivados::reglas()],
        ];
    }

    public function messages(): array
    {
        return ArchivosPrivados::mensajes('archivo') + ['archivo.required' => 'Selecciona el documento de la garantía.'];
    }
}
