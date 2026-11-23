<?php

namespace App\Actions\Seguridad;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class RegistrarAuditoria
{
    public function registrar(string $accion, ?User $usuario = null, array $campos = []): void
    {
        // Solo nombres de campos: nunca valores, credenciales, tokens o cookies.
        DB::table('eventos_auditoria')->insert([
            'user_id' => $usuario?->id,
            'accion' => $accion,
            'campos' => json_encode(array_values(array_intersect($campos, [
                'name', 'email', 'telefono', 'cargo', 'rol', 'activo',
            ])), JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
