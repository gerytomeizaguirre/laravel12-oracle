<?php

namespace App\Http\Requests\Areas;

use App\Models\Area;

class ActualizarAreaSolicitud extends GuardarAreaSolicitud
{
    public function authorize(): bool
    {
        $area = $this->route('area');

        return $area instanceof Area && ($this->user()?->can('update', $area) ?? false);
    }

    public function rules(): array
    {
        return [
            // El código es inmutable y el estado se cambia con las acciones de activar/desactivar.
            'codigo' => ['prohibited'],
            'activo' => ['prohibited'],
            ...$this->reglasComunes(),
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'codigo.prohibited' => 'El código del área no se puede modificar.',
            'activo.prohibited' => 'Usa las acciones Activar o Desactivar para cambiar el estado.',
        ];
    }
}
