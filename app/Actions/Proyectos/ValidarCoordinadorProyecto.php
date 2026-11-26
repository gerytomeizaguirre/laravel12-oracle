<?php

namespace App\Actions\Proyectos;

use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * M8.1: el coordinador interno (opcional) es personal institucional de la orden central: cuenta activa, Supervisor u
 * Operador, con asignación vigente al proceso y del área de la orden (Supervisor: área a su cargo; Operador: su área).
 * Se valida sobre la fila bloqueada. Coordinar no concede gestión: solo la consulta del proyecto (ProyectoPolicy).
 */
class ValidarCoordinadorProyecto
{
    public const MENSAJE = 'Selecciona un supervisor u operador activo del área de la orden con acceso al proceso del proyecto.';

    public function exigir(int $coordinadorId, Operacion $operacion): void
    {
        $usuario = User::query()->lockForUpdate()->find($coordinadorId);
        $rol = $usuario?->rolDefinido();
        $apto = $usuario !== null && $usuario->puedeAcceder() && in_array($rol, [Rol::Supervisor, Rol::Operador], true)
            && $operacion->proceso_id !== null && $usuario->tieneProcesoAsignado((int) $operacion->proceso_id)
            && ($rol === Rol::Supervisor ? $usuario->supervisaArea((int) $operacion->area_id) : (int) $usuario->area_id === (int) $operacion->area_id);

        if (! $apto) {
            throw ValidationException::withMessages(['coordinador_id' => self::MENSAJE]);
        }
    }
}
