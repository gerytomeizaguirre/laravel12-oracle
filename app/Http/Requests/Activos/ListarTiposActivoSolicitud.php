<?php

namespace App\Http\Requests\Activos;

use App\Models\TipoActivo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filtros del catálogo global de tipos de activo. */
class ListarTiposActivoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $tipo = $this->route('tipo');

        return $tipo instanceof TipoActivo ? ($this->user()?->can('view', $tipo) ?? false)
            : ($this->user()?->can('viewAny', TipoActivo::class) ?? false);
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos'])],
            'orden' => ['nullable', Rule::in(['codigo', 'nombre', 'recientes'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
