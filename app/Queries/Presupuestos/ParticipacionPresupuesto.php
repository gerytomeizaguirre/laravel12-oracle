<?php

namespace App\Queries\Presupuestos;

use App\Models\User;
use App\Models\VersionPresupuesto;
use Illuminate\Support\Facades\DB;

/**
 * D5: participación real en la preparación de una versión presupuestaria. Además de quien la creó y quien la presentó,
 * cuenta quien editó su justificación o agregó, editó o eliminó partidas: las partidas no guardan su autor, pero cada
 * cambio queda en la bitácora con el identificador de la versión. Las decisiones de autorización no cuentan como
 * preparación (un aprobador que devolvió una versión puede decidir su nueva presentación).
 */
class ParticipacionPresupuesto
{
    public const ACCIONES_PREPARACION = [
        'presupuesto.creado', 'presupuesto.version_creada', 'presupuesto.borrador_editado',
        'presupuesto.partida_agregada', 'presupuesto.partida_editada', 'presupuesto.partida_eliminada',
    ];

    public function preparo(User $actor, VersionPresupuesto $version): bool
    {
        if (in_array((int) $actor->id, [(int) $version->creada_por_id, (int) $version->presentada_por_id], true)) {
            return true;
        }

        return DB::table('eventos_auditoria')->where('entidad_tipo', 'presupuesto')
            ->where('entidad_id', $version->presupuesto_id)->where('actor_id', $actor->id)
            ->whereIn('accion', self::ACCIONES_PREPARACION)
            ->where('valores->version_id', (int) $version->id)
            ->exists();
    }

    /** @return list<int> personas que participaron en la preparación (para excluirlas como decisoras). */
    public function participantes(VersionPresupuesto $version): array
    {
        $ids = DB::table('eventos_auditoria')->where('entidad_tipo', 'presupuesto')
            ->where('entidad_id', $version->presupuesto_id)->whereIn('accion', self::ACCIONES_PREPARACION)
            ->where('valores->version_id', (int) $version->id)->whereNotNull('actor_id')
            ->distinct()->pluck('actor_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter([...$ids, (int) $version->creada_por_id, (int) $version->presentada_por_id])));
    }
}
