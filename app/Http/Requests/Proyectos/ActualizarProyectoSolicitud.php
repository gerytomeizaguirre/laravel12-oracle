<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\ModalidadProyecto;
use Illuminate\Foundation\Http\FormRequest;

/**
 * M8.1: edición de la ficha en borrador. Proceso, subárea, activo, supervisor y prioridad se gestionan en la orden
 * central; aquí se rechazan para que no se cambien de forma silenciosa desde el proyecto.
 */
class ActualizarProyectoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('proyecto')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'objetivo', 'alcance', 'motivo', 'justificacion_mixta'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        foreach (['coordinador_id', 'motivo', 'justificacion_mixta'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            ...ReglasProyecto::contenido(),
            'motivo' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'integer', 'min:1'],
            ...ReglasProyecto::controlServidor(),
            ...array_fill_keys(['proceso_id', 'subarea_id', 'activo_id', 'supervisor_id', 'prioridad', 'token_envio'], ['prohibited']),
        ];
    }

    public function messages(): array
    {
        $enOrden = 'Se gestiona en la orden central, no en el formulario del proyecto.';

        return [
            ...ReglasProyecto::mensajes(),
            'version.required' => 'El formulario no es válido. Vuelve a cargarlo.',
            'motivo.max' => 'El motivo no puede superar 2000 caracteres.',
            ...array_fill_keys(['proceso_id.prohibited', 'subarea_id.prohibited', 'activo_id.prohibited',
                'supervisor_id.prohibited', 'prioridad.prohibited'], $enOrden),
        ];
    }

    public function attributes(): array
    {
        return ReglasProyecto::atributos() + ['motivo' => 'motivo'];
    }

    /** @return array{nombre: string, objetivo: string, alcance: string, modalidad: string, justificacion_mixta: ?string, coordinador_id: ?int, fecha_inicio: string, fecha_limite: string, motivo: ?string, version: int} */
    public function datos(): array
    {
        return [
            'nombre' => $this->validated('nombre'),
            'objetivo' => $this->validated('objetivo'),
            'alcance' => $this->validated('alcance'),
            'modalidad' => ModalidadProyecto::from($this->validated('modalidad'))->value,
            // Solo un proyecto mixto conserva justificación; en las demás modalidades no aplica y se guarda vacía.
            'justificacion_mixta' => $this->validated('modalidad') === ModalidadProyecto::Mixta->value ? $this->validated('justificacion_mixta') : null,
            'coordinador_id' => $this->validated('coordinador_id') === null ? null : (int) $this->validated('coordinador_id'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
            'motivo' => $this->validated('motivo'),
            'version' => (int) $this->validated('version'),
        ];
    }
}
