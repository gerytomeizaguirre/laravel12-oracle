<?php

namespace App\Http\Requests\Recursos;

class ActualizarRecursoSolicitud extends GuardarRecursoSolicitud
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('recurso')) ?? false;
    }

    public function rules(): array
    {
        return [
            ...$this->reglasComunes(),
            // M9.1: el código es permanente; la versión protege frente a formularios obsoletos.
            'codigo' => ['prohibited'],
            'token_envio' => ['prohibited'],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }
}
