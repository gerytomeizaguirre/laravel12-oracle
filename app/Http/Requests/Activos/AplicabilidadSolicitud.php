<?php

namespace App\Http\Requests\Activos;

use Illuminate\Foundation\Http\FormRequest;

class AplicabilidadSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('tipo')) ?? false;
    }

    public function rules(): array
    {
        return ['proceso_id' => ['required', 'integer', 'exists:procesos,id']];
    }
}
