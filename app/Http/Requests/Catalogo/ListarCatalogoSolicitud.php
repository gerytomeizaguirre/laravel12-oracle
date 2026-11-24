<?php

namespace App\Http\Requests\Catalogo;

use App\Enums\Periodicidad;
use App\Models\CatalogoActividad;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarCatalogoSolicitud extends FormRequest
{
    protected $redirectRoute = 'catalogo.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', CatalogoActividad::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            // Contexto: IDs ajenos, inexistentes o incoherentes entre sí producen una lista vacía.
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'tipo_activo_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'periodicidad' => ['nullable', Rule::enum(Periodicidad::class)],
            'estado' => ['nullable', Rule::in(['activas', 'inactivas'])],
            'orden' => ['nullable', Rule::in(['codigo', 'nombre', 'recientes'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
