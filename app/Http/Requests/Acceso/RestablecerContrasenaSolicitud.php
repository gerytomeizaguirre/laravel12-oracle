<?php

namespace App\Http\Requests\Acceso;

use App\Rules\LongitudContrasena;
use Illuminate\Validation\Rules\Password;

class RestablecerContrasenaSolicitud extends RecuperarContrasenaSolicitud
{
    public function rules(): array
    {
        return parent::rules() + [
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'confirmed', 'max:72', new LongitudContrasena, Password::defaults()],
        ];
    }
}
