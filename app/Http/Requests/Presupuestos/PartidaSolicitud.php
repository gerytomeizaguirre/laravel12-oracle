<?php

namespace App\Http\Requests\Presupuestos;

/** El importe no se recibe: se calcula en GuardarPartida con aritmética decimal exacta. */
class PartidaSolicitud extends PresupuestoSolicitud
{
    public function rules(): array
    {
        return [
            'categoria_presupuestaria_id' => ['required', 'integer', 'min:1'],
            'concepto' => ['required', 'string', 'min:2', 'max:200'],
            'cantidad' => ['required', 'string', 'max:20'],
            'unidad' => ['nullable', 'string', 'max:30'],
            'precio_unitario' => ['required', 'string', 'max:20'],
            'token_envio' => ['nullable', 'uuid'],
        ] + $this->prohibidos();
    }

    public function attributes(): array
    {
        return ['categoria_presupuestaria_id' => 'categoría', 'precio_unitario' => 'precio unitario'];
    }
}
