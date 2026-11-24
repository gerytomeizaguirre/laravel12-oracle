<?php

namespace App\Http\Requests\Catalogo;

use App\Actions\Catalogo\ValidarPlantilla;
use Illuminate\Foundation\Http\FormRequest;

/** Forma de la regla. GestionarAplicacion revalida pertenencia y vigencia con filas bloqueadas. */
class GuardarAplicacionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('plantilla')) ?? false;
    }

    public function rules(): array
    {
        return ValidarPlantilla::reglasAplicacion();
    }

    public function messages(): array
    {
        return ValidarPlantilla::mensajes();
    }
}
