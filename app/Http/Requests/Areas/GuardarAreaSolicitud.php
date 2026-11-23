<?php

namespace App\Http\Requests\Areas;

use App\Enums\Rol;
use App\Models\Area;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class GuardarAreaSolicitud extends FormRequest
{
    public const PATRON_CODIGO = '/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/';

    public function authorize(): bool
    {
        return $this->user()?->can('create', Area::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['codigo', 'nombre', 'descripcion'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        if (is_string($this->input('codigo'))) {
            $this->merge(['codigo' => mb_strtoupper($this->input('codigo'))]);
        }
    }

    public function rules(): array
    {
        return [
            'codigo' => ['required', 'string', 'min:2', 'max:20', 'regex:'.self::PATRON_CODIGO, Rule::unique('areas', 'codigo')],
            'activo' => ['required', 'boolean'],
            ...$this->reglasComunes(),
        ];
    }

    /** @return array<string, list<mixed>> */
    protected function reglasComunes(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:120'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'responsable_id' => ['nullable', 'integer', $this->supervisorActivo()],
            'supervisores' => ['nullable', 'array', 'max:50'],
            'supervisores.*' => ['integer', 'distinct', $this->supervisorActivo()],
            // Datos de control y conceptos fuera del MVP no se aceptan desde el formulario.
            'creado_por_id' => ['prohibited'],
            'presupuesto' => ['prohibited'],
            'centro_costos' => ['prohibited'],
        ];
    }

    protected function supervisorActivo(): Exists
    {
        return Rule::exists('users', 'id')->where('rol', Rol::Supervisor->value)->where('activo', true);
    }

    public function messages(): array
    {
        return [
            'codigo.regex' => 'Usa solo letras mayúsculas sin tilde, números y guiones intermedios (por ejemplo, AREA-MNT).',
            'responsable_id.exists' => 'El responsable debe ser una cuenta activa con rol de supervisor.',
            'supervisores.*.exists' => 'Cada supervisor debe ser una cuenta activa con rol de supervisor.',
            'supervisores.*.distinct' => 'Un supervisor está repetido.',
        ];
    }

    /** @return array{codigo: string, nombre: string, descripcion: ?string, responsable_id: ?int, supervisores: list<int>, activo: bool} */
    public function datos(): array
    {
        return [
            'codigo' => (string) $this->validated('codigo'),
            'activo' => $this->boolean('activo'),
            ...$this->datosComunes(),
        ];
    }

    /** @return array{nombre: string, descripcion: ?string, responsable_id: ?int, supervisores: list<int>} */
    public function datosComunes(): array
    {
        return [
            'nombre' => $this->validated('nombre'),
            'descripcion' => $this->validated('descripcion') ?: null,
            'responsable_id' => $this->validated('responsable_id') === null ? null : (int) $this->validated('responsable_id'),
            'supervisores' => array_map('intval', $this->validated('supervisores') ?? []),
        ];
    }
}
