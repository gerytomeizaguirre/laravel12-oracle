<?php

namespace App\Http\Requests\Presupuestos;

/** Justificación de un borrador, presentación (observaciones) o nueva versión (token). */
class BorradorSolicitud extends PresupuestoSolicitud
{
    public function rules(): array
    {
        return [
            'justificacion' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'token_envio' => ['nullable', 'uuid'],
        ] + $this->prohibidos();
    }

    public function attributes(): array
    {
        return ['justificacion' => 'justificación'];
    }
}
