<?php

namespace App\Http\Requests\Activos;

use App\Actions\Activos\ValidarActivo;
use App\Models\TipoActivo;
use Illuminate\Foundation\Http\FormRequest;

class GuardarTipoActivoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $tipo = $this->route('tipo');

        return $tipo instanceof TipoActivo ? ($this->user()?->can('update', $tipo) ?? false)
            : ($this->user()?->can('create', TipoActivo::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(ValidarActivo::normalizar($this->all()));
    }

    public function rules(): array
    {
        return ValidarActivo::reglasTipo($this->route('tipo'));
    }

    public function messages(): array
    {
        return ValidarActivo::mensajes();
    }
}
