<?php

namespace App\Actions\Usuarios;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CambiarEstadoUsuario
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ProtegerUltimoAdministrador $ultimoAdministrador,
        private AjustarResponsabilidadesDeArea $responsabilidades,
    ) {}

    public function ejecutar(User $actor, User $usuario, bool $activo): User
    {
        return DB::transaction(function () use ($actor, $usuario, $activo) {
            $usuario = User::query()->lockForUpdate()->findOrFail($usuario->getKey());

            if ($actor->is($usuario)) {
                throw ValidationException::withMessages(['estado' => 'No puedes cambiar el estado de tu propia cuenta.']);
            }

            if ($usuario->activo === $activo) {
                return $usuario;
            }

            $this->ultimoAdministrador->verificar($usuario, (string) $usuario->rol, $activo, 'estado');
            $this->responsabilidades->aplicar($actor, $usuario, (string) $usuario->rol, $activo, $usuario->area_id, 'estado');

            $usuario->activo = $activo;
            if (! $activo) {
                // Invalida "recordar sesión"; las sesiones abiertas se cierran en VerificarCuentaActiva.
                $usuario->remember_token = Str::random(60);
            }
            $usuario->save();

            $this->auditoria->registrar($activo ? 'usuario.activado' : 'usuario.desactivado', $usuario, ['activo'], $actor, [
                'activo' => ['antes' => ! $activo, 'despues' => $activo],
            ]);

            return $usuario;
        });
    }
}
