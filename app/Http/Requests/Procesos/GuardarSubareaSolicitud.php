<?php

namespace App\Http\Requests\Procesos;

use App\Actions\Procesos\ValidarFicha;
use App\Models\Proceso;

class GuardarSubareaSolicitud extends GuardarProcesoSolicitud
{
    public function authorize(): bool
    {
        $proceso = $this->route('proceso');

        return $proceso instanceof Proceso && ($this->user()?->can('update', $proceso) ?? false);
    }

    public function rules(): array
    {
        return ValidarFicha::reglas($this->route('subarea'), $this->route('proceso'));
    }
}
