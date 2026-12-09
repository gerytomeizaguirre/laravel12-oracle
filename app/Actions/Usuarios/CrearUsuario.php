<?php

namespace App\Actions\Usuarios;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CrearUsuario
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array{name: string, email: string, telefono: ?string, cargo: ?string, tarifa_hora?: ?string, rol: string, activo: bool}  $datos */
    public function ejecutar(User $actor, array $datos): User
    {
        return DB::transaction(function () use ($actor, $datos) {
            $usuario = new User;
            $usuario->forceFill([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'telefono' => $datos['telefono'] ?? null,
                'cargo' => $datos['cargo'] ?? null,
                'tarifa_hora' => $datos['tarifa_hora'] ?? null,
                'rol' => $datos['rol'],
                'activo' => $datos['activo'],
                // Clave aleatoria que nadie conoce: la persona define la suya con la invitación.
                'password' => Str::password(64),
                'contrasena_pendiente' => true,
                'creado_por_id' => $actor->id,
            ])->save();

            $this->auditoria->registrar('usuario.creado', $usuario, array_values(array_filter(['name', 'email', 'telefono', 'cargo', $usuario->tarifa_hora !== null ? 'tarifa_hora' : null, 'rol', 'activo'])), $actor, [
                'rol' => ['antes' => null, 'despues' => $usuario->rol],
                'activo' => ['antes' => null, 'despues' => $usuario->activo],
            ]);

            return $usuario;
        });
    }
}
