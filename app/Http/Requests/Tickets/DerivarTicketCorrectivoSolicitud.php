<?php

namespace App\Http\Requests\Tickets;

use Illuminate\Foundation\Http\FormRequest;

class DerivarTicketCorrectivoSolicitud extends FormRequest
{
    protected $errorBag = 'derivacion';

    public function authorize(): bool
    {
        return $this->user()?->can('derivarCorrectivo', $this->route('ticket')) ?? false;
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'supervisor_id' => ['required', 'integer', 'min:1'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'ticket_id' => ['prohibited'],
            'proceso_id' => ['prohibited'],
            'subarea_id' => ['prohibited'],
            'activo_id' => ['prohibited'],
            'ejecutor_id' => ['prohibited'],
            'prioridad' => ['prohibited'],
            'falla_reportada' => ['prohibited'],
            'estado' => ['prohibited'],
            'origen' => ['prohibited'],
        ];
    }
}
