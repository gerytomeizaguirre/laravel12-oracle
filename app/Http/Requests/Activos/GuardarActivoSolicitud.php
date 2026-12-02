<?php

namespace App\Http\Requests\Activos;

use App\Actions\Activos\ValidarActivo;
use App\Models\Activo;
use Illuminate\Foundation\Http\FormRequest;

/** Forma de los datos. La coherencia proceso–subárea–tipo la vuelve a validar GuardarActivo con filas bloqueadas. */
class GuardarActivoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $activo = $this->route('activo');

        return $activo instanceof Activo ? ($this->user()?->can('update', $activo) ?? false)
            : ($this->user()?->can('create', Activo::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(ValidarActivo::normalizar($this->all()));
    }

    public function rules(): array
    {
        return ValidarActivo::reglasActivo($this->route('activo'), $this->all());
    }

    public function messages(): array
    {
        return ValidarActivo::mensajes();
    }
}
