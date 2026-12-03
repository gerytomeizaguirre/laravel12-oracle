<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\ModalidadProyecto;
use App\Enums\Prioridad;
use App\Models\Proyecto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M8.1: forma de los datos de un proyecto nuevo. Proceso, subárea, activo, supervisor y coordinador se revalidan con
 * filas bloqueadas en CrearProyecto (vía CrearOperacion). Código, orden, estado, área y autor los fija el servidor.
 */
class GuardarProyectoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Proyecto::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'objetivo', 'alcance', 'justificacion_mixta'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        foreach (['subarea_id', 'activo_id', 'coordinador_id', 'justificacion_mixta'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            ...ReglasProyecto::contenido(),
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'supervisor_id' => ['required', 'integer', 'min:1'],
            'prioridad' => ['required', 'string', Rule::enum(Prioridad::class)],
            'token_envio' => ['required', 'uuid'],
            ...ReglasProyecto::controlServidor(),
        ];
    }

    public function messages(): array
    {
        return [
            ...ReglasProyecto::mensajes(),
            'proceso_id.required' => 'Selecciona el proceso del proyecto.',
            'supervisor_id.required' => 'Selecciona el supervisor a cargo de la orden central.',
            'prioridad.required' => 'Selecciona la prioridad de la orden central.',
            'token_envio.required' => 'El formulario no es válido. Vuelve a abrirlo e inténtalo de nuevo.',
            'token_envio.uuid' => 'El formulario no es válido. Vuelve a abrirlo e inténtalo de nuevo.',
        ];
    }

    public function attributes(): array
    {
        return ReglasProyecto::atributos();
    }

    /** @return array{nombre: string, objetivo: string, alcance: string, modalidad: string, justificacion_mixta: ?string, proceso_id: int, subarea_id: ?int, activo_id: ?int, supervisor_id: int, coordinador_id: ?int, prioridad: string, fecha_inicio: string, fecha_limite: string} */
    public function datos(): array
    {
        $entero = fn (string $campo) => $this->validated($campo) === null ? null : (int) $this->validated($campo);

        return [
            'nombre' => $this->validated('nombre'),
            'objetivo' => $this->validated('objetivo'),
            'alcance' => $this->validated('alcance'),
            'modalidad' => ModalidadProyecto::from($this->validated('modalidad'))->value,
            // Solo un proyecto mixto conserva justificación; en las demás modalidades no aplica y se guarda vacía.
            'justificacion_mixta' => $this->validated('modalidad') === ModalidadProyecto::Mixta->value ? $this->validated('justificacion_mixta') : null,
            'proceso_id' => (int) $this->validated('proceso_id'),
            'subarea_id' => $entero('subarea_id'),
            'activo_id' => $entero('activo_id'),
            'supervisor_id' => (int) $this->validated('supervisor_id'),
            'coordinador_id' => $entero('coordinador_id'),
            'prioridad' => $this->validated('prioridad'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
        ];
    }

    public function token(): string
    {
        return $this->validated('token_envio');
    }
}
