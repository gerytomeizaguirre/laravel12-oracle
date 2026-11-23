<?php

namespace App\Http\Requests\Usuarios;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class ActualizarUsuarioSolicitud extends GuardarUsuarioSolicitud
{
    public function authorize(): bool
    {
        $usuario = $this->route('usuario');

        return $usuario instanceof User && ($this->user()?->can('administrar', $usuario) ?? false);
    }

    protected function reglaCorreoUnico(): Unique
    {
        return Rule::unique('users', 'email')->ignore($this->route('usuario'));
    }
}
