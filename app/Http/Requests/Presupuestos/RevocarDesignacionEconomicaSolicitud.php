<?php

namespace App\Http\Requests\Presupuestos;

use App\Enums\Rol;
use Illuminate\Foundation\Http\FormRequest;

class RevocarDesignacionEconomicaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $usuario = $this->user();

        return $usuario !== null && (bool) $usuario->activo && $usuario->tienePermiso('usuarios.administrar')
            && $usuario->rolDefinido() === Rol::Administrador;
    }

    public function rules(): array
    {
        return ['motivo' => ['required', 'string', 'min:10', 'max:500']];
    }
}
