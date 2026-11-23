<?php

namespace App\Actions\Areas;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class VerificarSupervisores
{
    /**
     * Revalida dentro de la transacción que el responsable y los supervisores siguen siendo
     * supervisores activos. Devuelve el conjunto final: el responsable siempre supervisa su área.
     *
     * @param  list<int>  $supervisores
     * @return list<int>
     */
    public function conjuntoFinal(?int $responsableId, array $supervisores): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter([...$supervisores, $responsableId]))));
        sort($ids);

        if ($ids === []) {
            return [];
        }

        $validos = User::query()
            ->whereKey($ids)
            ->where('rol', Rol::Supervisor->value)
            ->where('activo', true)
            ->lockForUpdate()
            ->count();

        if ($validos !== count($ids)) {
            throw ValidationException::withMessages([
                'supervisores' => 'El responsable y los supervisores deben ser cuentas activas con rol de supervisor.',
            ]);
        }

        return $ids;
    }
}
