<?php

namespace App\Http\Requests\Usuarios;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class GuardarUsuarioSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'email', 'telefono', 'cargo'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', $this->reglaCorreoUnico()],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() .\-]+$/'],
            'cargo' => ['nullable', 'string', 'max:120'],
            'rol' => ['required', 'string', Rule::enum(Rol::class)],
            'activo' => ['required', 'boolean'],
            // Versión reducida: sin áreas. La infraestructura base del Operador se asigna en Organización.
            'area_id' => ['prohibited'],
            // Nunca se aceptan contraseñas ni datos de control desde el formulario.
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
            'contrasena_pendiente' => ['prohibited'],
        ];
    }

    protected function reglaCorreoUnico(): Unique
    {
        return Rule::unique('users', 'email');
    }

    public function messages(): array
    {
        return [
        ];
    }

    /** @return array{name: string, email: string, telefono: ?string, cargo: ?string, rol: string, activo: bool} */
    public function datos(): array
    {
        return [
            'name' => $this->validated('name'),
            'email' => $this->validated('email'),
            'telefono' => $this->validated('telefono') ?: null,
            'cargo' => $this->validated('cargo') ?: null,
            'rol' => $this->validated('rol'),
            'activo' => $this->boolean('activo'),
        ];
    }
}
