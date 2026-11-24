<?php

namespace App\Http\Requests\Recursos;

class ActualizarRecursoSolicitud extends GuardarRecursoSolicitud
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('recurso')) ?? false;
    }
}
