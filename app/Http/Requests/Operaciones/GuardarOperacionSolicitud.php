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
            // M5.2: identificador de envío generado al mostrar el formulario (evita duplicados por reenvío).
            'token_envio' => ['nullable', 'uuid'],
            // M5.2: plantilla elegida en el despacho. Solo orienta la redirección al registro de la actividad,
            // donde se vuelve a validar su aplicabilidad; nunca se guarda en la orden.
            'plantilla_sugerida' => ['nullable', 'integer', 'min:1'],
            ...$this->reglasComunes(),
        ];
    }

    public function token(): ?string
    {
        return $this->validated('token_envio') ?: null;
    }

    public function plantillaSugerida(): ?int
    {
        return $this->validated('plantilla_sugerida') === null ? null : (int) $this->validated('plantilla_sugerida');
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
            // M5.1: contexto opcional. Pertenencia, vigencia y alcance se validan con bloqueo en ResolverContextoOperacion.
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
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

    /**
     * El contexto solo se incluye si la solicitud trae alguno de sus campos: así, editar desde el formulario
     * actual (que no los envía) conserva el proceso, la subárea y el activo de la orden.
     *
     * @return array{nombre: string, objetivo: string, descripcion: ?string, area_id: ?int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string, proceso_id?: ?int, subarea_id?: ?int, activo_id?: ?int}
     */
    public function datos(): array
    {
        $contexto = [];
        if ($this->exists('proceso_id') || $this->exists('subarea_id') || $this->exists('activo_id')) {
            foreach (['proceso_id', 'subarea_id', 'activo_id'] as $campo) {
                $contexto[$campo] = $this->validated($campo) === null ? null : (int) $this->validated($campo);
            }
        }

        return $contexto + [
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
