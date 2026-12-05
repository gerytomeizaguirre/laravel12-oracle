<?php

namespace App\Http\Requests\Activos;

use App\Enums\EstadoTecnico;
use App\Models\Activo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarActivosSolicitud extends FormRequest
{
    protected $redirectRoute = 'activos.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Activo::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            // IDs ajenos o inexistentes producen una lista vacía; no se consulta su existencia fuera del alcance.
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'tipo_activo_id' => ['nullable', 'integer', 'min:1'],
            'estado_tecnico' => ['nullable', Rule::enum(EstadoTecnico::class)],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos'])],
            'cobertura' => ['nullable', Rule::in(['sin_plan'])],
            'orden' => ['nullable', Rule::in(['codigo', 'nombre', 'recientes'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
