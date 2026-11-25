<?php

namespace App\Http\Requests\Tickets;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

class IniciarAtencionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket && $this->user()->can('iniciarAtencion', $this->route('ticket'));
    }

    public function rules(): array
    {
        return ['version' => ['required', 'integer', 'min:1'], 'estado' => ['prohibited'], 'responsable_id' => ['prohibited']];
    }
}
