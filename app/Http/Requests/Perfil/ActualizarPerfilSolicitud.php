<?php

namespace App\Http\Requests\Perfil;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ActualizarPerfilSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->user()) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge(['email' => mb_strtolower(trim($this->email))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($this->user()->id)],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() .\-]+$/'],
            'cargo' => ['nullable', 'string', 'max:120'],
            'current_password' => [Rule::requiredIf($this->email !== $this->user()->email), 'nullable', 'string', 'current_password:web'],
            'rol' => ['prohibited'],
            'activo' => ['prohibited'],
            'area_id' => ['prohibited'],
            'password' => ['prohibited'],
        ];
    }
}
