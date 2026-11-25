<?php

namespace App\Http\Requests\Tickets;

use App\Models\Evidencia;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegistrarSeguimientoSolicitud extends FormRequest
{
    protected $errorBag = 'seguimiento';

    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket && $this->user()->can('agregarSeguimiento', $this->route('ticket'));
    }

    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::in(['actuacion', 'comentario', 'observacion'])],
            'nota' => ['required', 'string', 'min:10', 'max:5000'],
            'archivo' => ['nullable', 'file', 'extensions:'.implode(',', Evidencia::EXTENSIONES),
                'mimes:'.implode(',', Evidencia::EXTENSIONES), 'mimetypes:'.implode(',', Evidencia::MIMES),
                'max:'.Evidencia::TAMANO_MAXIMO_KB],
            'token_envio' => ['required', 'uuid'],
            'version' => ['required', 'integer', 'min:1'],
            'user_id' => ['prohibited'], 'estado' => ['prohibited'], 'ticket_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'archivo.extensions' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimes' => 'Solo se admiten archivos JPG, PNG o PDF.',
            'archivo.mimetypes' => 'El contenido no corresponde a un JPG, PNG o PDF.',
            'archivo.max' => 'El archivo no debe superar 10 MB.',
        ];
    }
}
