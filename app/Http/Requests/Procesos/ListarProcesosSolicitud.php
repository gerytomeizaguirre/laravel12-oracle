<?php

namespace App\Http\Requests\Procesos;

use App\Models\Proceso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarProcesosSolicitud extends FormRequest
{
    protected $redirectRoute = 'procesos.index';

    public function authorize(): bool
    {
        $proceso = $this->route('proceso');

        return $proceso instanceof Proceso ? $this->user()->can('view', $proceso)
            : ($this->user()?->can('viewAny', Proceso::class) ?? false);
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos'])],
            // Un filtro ajeno produce lista vacía; no consulta la existencia de IDs fuera del alcance.
            'area_id' => ['nullable', 'integer', 'min:1'],
            'responsable' => ['nullable', Rule::in(['con', 'sin'])],
            'orden' => ['nullable', Rule::in(['codigo', 'nombre', 'recientes'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
