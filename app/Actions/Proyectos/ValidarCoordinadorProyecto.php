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
        if (! self::apto(User::query()->lockForUpdate()->find($coordinadorId), $operacion)) {
            throw ValidationException::withMessages(['coordinador_id' => self::MENSAJE]);
        }
    }

    /**
     * Personal institucional con alcance sobre el trabajo de la orden. M8.3 aplica la misma regla a los ejecutores
     * internos (una cuenta activa sin alcance no basta).
     */
    public static function apto(?User $usuario, Operacion $operacion): bool
    {
        $rol = $usuario?->rolDefinido();

        return $usuario !== null && $usuario->puedeAcceder() && in_array($rol, [Rol::Supervisor, Rol::Operador], true)
            && $operacion->proceso_id !== null && $usuario->tieneProcesoAsignado((int) $operacion->proceso_id)
            && ($rol === Rol::Supervisor ? $usuario->supervisaArea((int) $operacion->area_id) : (int) $usuario->area_id === (int) $operacion->area_id);
    }
}
