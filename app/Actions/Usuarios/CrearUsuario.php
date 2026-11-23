<?php

namespace App\Actions\Usuarios;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrearUsuario
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array{name: string, email: string, telefono: ?string, cargo: ?string, rol: string, activo: bool, area_id: ?int}  $datos */
    public function ejecutar(User $actor, array $datos): User
    {
        return DB::transaction(function () use ($actor, $datos) {
            // Revalidar dentro de la transacción: el área pudo desactivarse tras la validación.
            if ($datos['area_id'] !== null
                && ! Area::query()->whereKey($datos['area_id'])->where('activo', true)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']);
            }

            $usuario = new User;
            $usuario->forceFill([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'telefono' => $datos['telefono'] ?? null,
                'cargo' => $datos['cargo'] ?? null,
                'rol' => $datos['rol'],
                'activo' => $datos['activo'],
                'area_id' => $datos['area_id'],
                // Clave aleatoria que nadie conoce: la persona define la suya con la invitación.
                'password' => Str::password(64),
                'contrasena_pendiente' => true,
                'creado_por_id' => $actor->id,
            ])->save();

            $this->auditoria->registrar('usuario.creado', $usuario, ['name', 'email', 'telefono', 'cargo', 'rol', 'activo', 'area_id'], $actor, [
                'rol' => ['antes' => null, 'despues' => $usuario->rol],
                'activo' => ['antes' => null, 'despues' => $usuario->activo],
                'area_id' => ['antes' => null, 'despues' => $usuario->area_id],
            ]);

            return $usuario;
        });
    }
}
