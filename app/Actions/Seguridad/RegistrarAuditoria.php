<?php

namespace App\Actions\Seguridad;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class RegistrarAuditoria
{
    private const CAMPOS = ['name', 'email', 'telefono', 'cargo', 'rol', 'activo'];

    private const VALORES = ['rol', 'activo'];

    /**
     * @param  User|null  $usuario  cuenta afectada
     * @param  list<string>  $campos  nombres de campos modificados; nunca sus valores
     * @param  array<string, array{antes: mixed, despues: mixed}>  $valores  solo rol y estado
     * @param  User|null  $actor  quien ejecuta la acción; por defecto, la misma cuenta afectada
     */
    public function registrar(string $accion, ?User $usuario = null, array $campos = [], ?User $actor = null, array $valores = []): void
    {
        // Nunca registrar credenciales, tokens, cookies ni datos personales.
        $valores = array_intersect_key($valores, array_flip(self::VALORES));

        DB::table('eventos_auditoria')->insert([
            'user_id' => $usuario?->id,
            'actor_id' => ($actor ?? $usuario)?->id,
            'accion' => $accion,
            'campos' => json_encode(array_values(array_intersect($campos, self::CAMPOS)), JSON_THROW_ON_ERROR),
            'valores' => $valores === [] ? null : json_encode($valores, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
