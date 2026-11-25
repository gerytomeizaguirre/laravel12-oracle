<?php

namespace App\Http\Requests\Tickets;

use App\Enums\TipoTicket;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegistrarTicketSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Ticket::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['subarea_id', 'activo_id'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::enum(TipoTicket::class)],
            'titulo' => ['required', 'string', 'min:3', 'max:150'],
            'descripcion' => ['required', 'string', 'min:10', 'max:5000'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'creado_por_id' => ['prohibited'], 'codigo' => ['prohibited'],
            'prioridad' => ['prohibited'], 'estado' => ['prohibited'], 'responsable_id' => ['prohibited'],
        ];
    }
}
