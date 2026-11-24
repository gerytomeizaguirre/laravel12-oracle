<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Models\Operacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Datos esenciales de una operación. Las reglas que dependen de otras filas (área a cargo,
 * supervisor asignado al área) se revalidan con bloqueo en VerificarResponsablesOperacion.
 */
class GuardarOperacionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Operacion::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'objetivo', 'descripcion'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'area_id' => ['required', 'integer', Rule::exists('areas', 'id')->where('activo', true)],
            'accion' => ['required', 'string', Rule::in(['borrador', 'planificar'])],
            ...$this->reglasComunes(),
        ];
    }

    /** @return array<string, list<mixed>> */
    protected function reglasComunes(): array
    {
        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'objetivo' => ['required', 'string', 'min:10', 'max:2000'],
            'descripcion' => ['nullable', 'string', 'max:5000'],
            'supervisor_id' => ['required', 'integer',
                Rule::exists('users', 'id')->where('rol', Rol::Supervisor->value)->where('activo', true)],
            'prioridad' => ['required', 'string', Rule::enum(Prioridad::class)],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            // Datos de control y conceptos fuera del MVP no se aceptan desde el formulario.
            'codigo' => ['prohibited'],
            'estado' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
            'fecha_cierre' => ['prohibited'],
            'presupuesto' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'area_id.exists' => 'Selecciona un área activa.',
            'supervisor_id.exists' => 'El supervisor debe ser una cuenta activa con rol de supervisor.',
            'fecha_limite.after_or_equal' => 'La fecha límite debe ser igual o posterior a la fecha de inicio.',
            'codigo.prohibited' => 'El código se genera automáticamente y no puede modificarse.',
            'estado.prohibited' => 'El estado se cambia con las acciones del ciclo de vida, no desde este formulario.',
        ];
    }

    public function planificar(): bool
    {
        return $this->validated('accion') === 'planificar';
    }

    /** @return array{nombre: string, objetivo: string, descripcion: ?string, area_id: ?int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string} */
    public function datos(): array
    {
        return [
            'nombre' => $this->validated('nombre'),
            'objetivo' => $this->validated('objetivo'),
            'descripcion' => $this->validated('descripcion') ?: null,
            'area_id' => $this->validated('area_id') === null ? null : (int) $this->validated('area_id'),
            'supervisor_id' => (int) $this->validated('supervisor_id'),
            'prioridad' => $this->validated('prioridad'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
        ];
    }
}
