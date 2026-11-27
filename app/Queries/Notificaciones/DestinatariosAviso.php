<?php

namespace App\Queries\Notificaciones;

use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * M11.2: destinatarios que pueden determinarse con certeza a partir de las reglas vigentes. Se parte solo de las
 * designaciones explícitas de aprobador del área (M5.3) y se confirma cada candidato con la misma Policy que la acción
 * exigirá al decidir. No se infieren jefes de área ni se avisa a Administradores (D-04/D-05 pendientes).
 */
class DestinatariosAviso
{
    /** @param  list<int>  $excluidos  personas que la acción no permitirá decidir (solicitante, autor de la versión) */
    public function decisoresAutorizacion(Operacion $operacion, array $excluidos): array
    {
        return $this->candidatos($operacion, $excluidos, 'decidirAutorizacion');
    }

    /** @param  list<int>  $excluidos */
    public function revisoresRecepcion(Operacion $operacion, array $excluidos): array
    {
        return $this->candidatos($operacion, $excluidos, 'revisarRecepcion');
    }

    /** @return list<int> */
    private function candidatos(Operacion $operacion, array $excluidos, string $habilidad): array
    {
        if ($operacion->area_id === null) {
            return [];
        }

        return User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)
            ->whereIn('id', fn ($q) => $q->select('user_id')->from('aprobadores_area')->where('area_id', $operacion->area_id)->where('activo', true))
            ->whereNotIn('id', $excluidos ?: [0])->orderBy('id')->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows($habilidad, $operacion))
            ->map(fn (User $u) => (int) $u->id)->values()->all();
    }
}
