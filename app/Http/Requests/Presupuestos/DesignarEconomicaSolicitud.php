<?php

namespace App\Http\Requests\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\Rol;
use Illuminate\Foundation\Http\FormRequest;

/** D-04 §2.4: formato de una designación económica. La Action revalida reglas y relaciones con filas bloqueadas. */
class DesignarEconomicaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $usuario = $this->user();

        return $usuario !== null && (bool) $usuario->activo && $usuario->tienePermiso('usuarios.administrar')
            && $usuario->rolDefinido() === Rol::Administrador;
    }

    public function rules(): array
    {
        return GestionarDesignacionEconomica::reglas();
    }
}
