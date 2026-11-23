<?php

namespace App\Http\Requests\Usuarios;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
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
            // Área principal: obligatoria para Operador; debe estar activa, salvo que sea la actual.
            'area_id' => ['nullable', 'required_if:rol,'.Rol::Operador->value, 'integer', $this->reglaArea()],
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

    protected function areaActual(): ?int
    {
        return null;
    }

    protected function reglaArea(): Exists
    {
        $actual = $this->areaActual();

        return Rule::exists('areas', 'id')->where(fn ($consulta) => $consulta->where(
            fn ($q) => $q->where('activo', true)->when($actual !== null, fn ($q) => $q->orWhere('id', $actual))
        ));
    }

    public function messages(): array
    {
        return [
            'area_id.required_if' => 'Selecciona el área principal: es obligatoria para el rol Operador.',
            'area_id.exists' => 'Selecciona un área activa.',
        ];
    }

    /** @return array{name: string, email: string, telefono: ?string, cargo: ?string, rol: string, activo: bool, area_id: ?int} */
    public function datos(): array
    {
        return [
            'area_id' => $this->validated('area_id') === null ? null : (int) $this->validated('area_id'),
            'name' => $this->validated('name'),
            'email' => $this->validated('email'),
            'telefono' => $this->validated('telefono') ?: null,
            'cargo' => $this->validated('cargo') ?: null,
            'rol' => $this->validated('rol'),
            'activo' => $this->boolean('activo'),
        ];
    }
}
