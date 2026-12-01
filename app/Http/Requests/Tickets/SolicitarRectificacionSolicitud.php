<?php

namespace App\Http\Requests\Tickets;

use App\Models\Evidencia;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

class SolicitarRectificacionSolicitud extends FormRequest
{
    protected $errorBag = 'rectificacion';

    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket
            && $this->user()->can('solicitarRectificacion', $this->route('ticket'));
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:10', 'max:2000'],
            'archivo' => ['required', 'file', 'extensions:'.implode(',', Evidencia::EXTENSIONES),
                'mimes:'.implode(',', Evidencia::EXTENSIONES), 'mimetypes:'.implode(',', Evidencia::MIMES),
                'max:'.Evidencia::TAMANO_MAXIMO_KB],
            'ticket_id' => ['prohibited'], 'verificacion_ticket_id' => ['prohibited'],
            'solicitada_por_id' => ['prohibited'], 'estado' => ['prohibited'],
        ];
    }
}
