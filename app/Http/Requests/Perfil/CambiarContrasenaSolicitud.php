<?php

namespace App\Http\Requests\Perfil;

use App\Rules\LongitudContrasena;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class CambiarContrasenaSolicitud extends FormRequest
{
    protected $errorBag = 'contrasena';

    public function authorize(): bool
    {
        return $this->user()?->tienePermiso('perfil.contrasena') ?? false;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', 'max:72', new LongitudContrasena, Password::defaults()],
        ];
    }
}
