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
        // Plan v4: la tarifa se escribe en quetzales; se aceptan separadores de miles («1,250.50»).
        if (is_string($this->input('tarifa_hora'))) {
            $this->merge(['tarifa_hora' => str_replace([',', ' '], '', trim($this->input('tarifa_hora')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', $this->reglaCorreoUnico()],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() .\-]+$/'],
            'cargo' => ['nullable', 'string', 'max:120'],
            // Plan v4: tarifa por hora del integrante (costo de su tiempo de trabajo). Solo la fija el Administrador.
            'tarifa_hora' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999.99'],
            'rol' => ['required', 'string', Rule::enum(Rol::class)],
            'activo' => ['required', 'boolean'],
            // Versión reducida: sin áreas. Las infraestructuras del Operador se asignan en Organización.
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
            'tarifa_hora.numeric' => 'Escribe la tarifa por hora como un número (por ejemplo 120 o 120.50).',
            'tarifa_hora.decimal' => 'La tarifa por hora admite hasta 2 decimales.',
            'tarifa_hora.max' => 'La tarifa por hora no puede superar Q 99,999.99.',
        ];
    }

    /** @return array{name: string, email: string, telefono: ?string, cargo: ?string, tarifa_hora: ?string, rol: string, activo: bool} */
    public function datos(): array
    {
        return [
            'name' => $this->validated('name'),
            'email' => $this->validated('email'),
            'telefono' => $this->validated('telefono') ?: null,
            'cargo' => $this->validated('cargo') ?: null,
            'rol' => $this->validated('rol'),
            'activo' => $this->boolean('activo'),
            // La tarifa solo viaja si el formulario la envía: otra edición nunca la borra por omisión.
        ] + ($this->exists('tarifa_hora') ? ['tarifa_hora' => ($t = $this->validated('tarifa_hora')) === null || $t === '' ? null : number_format((float) $t, 2, '.', '')] : []);
    }
}
