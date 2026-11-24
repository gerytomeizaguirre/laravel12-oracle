<?php

namespace App\Http\Requests\Procesos;

use App\Enums\Rol;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AccesoProcesoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('proceso')) ?? false;
    }

    public function rules(): array
    {
        return $this->isMethod('GET') ? [
            'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'],
        ] : [
            'usuario_id' => ['required', 'integer', Rule::exists('users', 'id')->where('activo', true)->whereIn('rol', Rol::valores())],
        ];
    }
}
