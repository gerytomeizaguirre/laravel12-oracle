<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\EstadoOperacion;
use App\Enums\ModalidadProyecto;
use App\Models\Proyecto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M8.1: filtros permitidos de la bandeja de proyectos (lista cerrada; nada se concatena en SQL). */
class ListarProyectosSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Proyecto::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'modalidad' => ['nullable', 'string', Rule::enum(ModalidadProyecto::class)],
            'estado' => ['nullable', 'string', Rule::enum(EstadoOperacion::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'modalidad.enum' => 'Selecciona una modalidad válida.',
            'estado.enum' => 'Selecciona un estado válido.',
            'proceso_id.integer' => 'Selecciona un proceso válido.',
            'q.max' => 'La búsqueda no puede superar 100 caracteres.',
        ];
    }
}
