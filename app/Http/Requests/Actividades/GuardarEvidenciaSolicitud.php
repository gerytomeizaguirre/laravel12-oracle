<?php

namespace App\Http\Requests\Actividades;

use App\Models\Evidencia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class GuardarEvidenciaSolicitud extends FormRequest
{
    protected $errorBag = 'evidencia';

    public function authorize(): bool
    {
        return $this->user()?->can('agregarSeguimiento', $this->route('actividad')) ?? false;
    }

    public function rules(): array
    {
        // La extensión enviada y el tipo real del contenido deben estar en la lista permitida.
        return ['archivo' => ['required', 'file',
            'extensions:'.implode(',', Evidencia::EXTENSIONES),
            'mimes:'.implode(',', Evidencia::EXTENSIONES),
            'mimetypes:'.implode(',', Evidencia::MIMES),
            'max:'.Evidencia::TAMANO_MAXIMO_KB]];
    }

    public function messages(): array
    {
        return [
            'archivo.required' => 'Selecciona un archivo.',
            'archivo.uploaded' => 'No se pudo subir el archivo. Comprueba que no supere 10 MB.',
            'archivo.extensions' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimes' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimetypes' => 'El contenido del archivo no corresponde a un JPG, PNG o PDF.',
            'archivo.max' => 'El archivo no debe superar 10 MB.',
        ];
    }

    public function archivo(): UploadedFile
    {
        return $this->file('archivo');
    }
}
