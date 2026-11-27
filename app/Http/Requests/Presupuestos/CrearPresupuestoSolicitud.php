<?php

namespace App\Http\Requests\Presupuestos;

class CrearPresupuestoSolicitud extends PresupuestoSolicitud
{
    public function rules(): array
    {
        return [
            'moneda_id' => ['required', 'integer', 'min:1'],
            'justificacion' => ['nullable', 'string', 'max:2000'],
            'token_envio' => ['required', 'uuid'],
        ] + $this->prohibidos();
    }

    public function attributes(): array
    {
        return ['moneda_id' => 'moneda', 'justificacion' => 'justificación'];
    }
}
