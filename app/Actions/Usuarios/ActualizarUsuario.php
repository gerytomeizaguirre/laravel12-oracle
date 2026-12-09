<?php

namespace App\Actions\Usuarios;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ActualizarUsuario
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ProtegerUltimoAdministrador $ultimoAdministrador,
    ) {}

    /** @param  array{name: string, email: string, telefono: ?string, cargo: ?string, tarifa_hora?: ?string, rol: string, activo: bool}  $datos */
    public function ejecutar(User $actor, User $usuario, array $datos): User
    {
        return DB::transaction(function () use ($actor, $usuario, $datos) {
            // Releer dentro de la transacción para decidir sobre el estado vigente.
            $usuario = User::query()->lockForUpdate()->findOrFail($usuario->getKey());

            if ($actor->is($usuario) && ! $datos['activo']) {
                throw ValidationException::withMessages(['activo' => 'No puedes desactivar tu propia cuenta.']);
            }

            $campo = $datos['rol'] !== $usuario->rol ? 'rol' : 'activo';
            $this->ultimoAdministrador->verificar($usuario, $datos['rol'], $datos['activo'], $campo);

            $antes = ['rol' => $usuario->rol, 'activo' => $usuario->activo, 'email' => $usuario->email];
            $usuario->forceFill([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'telefono' => $datos['telefono'] ?? null,
                'cargo' => $datos['cargo'] ?? null,
                // La tarifa solo cambia si el formulario la envía (el importe no se copia a la bitácora: solo el campo).
                'tarifa_hora' => array_key_exists('tarifa_hora', $datos) ? $datos['tarifa_hora'] : $usuario->tarifa_hora,
                'rol' => $datos['rol'],
                'activo' => $datos['activo'],
            ]);
            $campos = array_keys($usuario->getDirty());

            if ($campos === []) {
                return $usuario;
            }

            if ($usuario->isDirty('email')) {
                // Los enlaces pendientes pertenecen al correo anterior.
                $this->revocarEnlaces($antes['email']);
                $usuario->email_verified_at = null;
            }

            if ($usuario->isDirty('activo') && ! $usuario->activo) {
                $usuario->remember_token = Str::random(60);
            }

            $usuario->save();

            $valores = [];
            foreach (['rol', 'activo'] as $clave) {
                if (in_array($clave, $campos, true)) {
                    $valores[$clave] = ['antes' => $antes[$clave], 'despues' => $usuario->{$clave}];
                }
            }

            $this->auditoria->registrar('usuario.actualizado', $usuario, $campos, $actor, $valores);
            if (isset($valores['rol'])) {
                $this->auditoria->registrar('usuario.rol_cambiado', $usuario, ['rol'], $actor, ['rol' => $valores['rol']]);
            }
            if (isset($valores['activo'])) {
                $this->auditoria->registrar($usuario->activo ? 'usuario.activado' : 'usuario.desactivado', $usuario, ['activo'], $actor, ['activo' => $valores['activo']]);
            }

            return $usuario;
        });
    }

    private function revocarEnlaces(string $email): void
    {
        foreach (['users', 'invitaciones'] as $broker) {
            DB::table(config("auth.passwords.$broker.table"))->where('email', $email)->delete();
        }
    }
}
