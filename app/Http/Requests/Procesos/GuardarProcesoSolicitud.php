<?php

namespace App\Http\Requests\Procesos;

use App\Actions\Procesos\ValidarFicha;
use App\Models\Proceso;
use Illuminate\Foundation\Http\FormRequest;

class GuardarProcesoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $proceso = $this->route('proceso');

        return $proceso instanceof Proceso ? $this->user()->can('update', $proceso)
            : ($this->user()?->can('create', Proceso::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(ValidarFicha::normalizar($this->all()));
    }

    public function rules(): array
    {
        return ValidarFicha::reglas($this->route('proceso'));
    }

    public function messages(): array
    {
        return ValidarFicha::mensajes();
    }
}
