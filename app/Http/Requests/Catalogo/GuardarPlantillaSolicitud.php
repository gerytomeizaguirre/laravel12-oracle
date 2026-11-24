<?php

namespace App\Http\Requests\Catalogo;

use App\Actions\Catalogo\ValidarPlantilla;
use App\Models\CatalogoActividad;
use Illuminate\Foundation\Http\FormRequest;

/** Forma de los datos. GuardarPlantilla vuelve a validar con la plantilla bloqueada. */
class GuardarPlantillaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $plantilla = $this->route('plantilla');

        return $plantilla instanceof CatalogoActividad ? ($this->user()?->can('update', $plantilla) ?? false)
            : ($this->user()?->can('create', CatalogoActividad::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->replace(ValidarPlantilla::normalizar($this->all()));
    }

    public function rules(): array
    {
        return ValidarPlantilla::reglasPlantilla($this->route('plantilla'), $this->all());
    }

    public function messages(): array
    {
        return ValidarPlantilla::mensajes();
    }
}
