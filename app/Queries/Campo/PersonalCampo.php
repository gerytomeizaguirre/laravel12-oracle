<?php

namespace App\Queries\Campo;

use App\Enums\Rol;
use App\Models\CuadrillaIntegrante;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Equipos de campo, etapa 2: personas que ejecutan trabajo (Operador y Supervisor activos) dentro del alcance del actor.
 *
 * - Administrador: todas.
 * - Supervisor: las de sus áreas (área del usuario, o áreas que supervisan).
 * - Auditor: las de áreas con algún proceso asignado.
 * - Operador: él mismo y los integrantes vigentes de su cuadrilla.
 */
class PersonalCampo
{
    /** @return Builder<User> */
    public static function visiblePara(User $actor): Builder
    {
        $base = User::query()->where('users.activo', true)->whereIn('users.rol', [Rol::Operador->value, Rol::Supervisor->value]);
        $deAreas = fn (Builder $q, $areas) => $q->where(fn (Builder $w) => $w->whereIn('users.area_id', $areas)
            ->orWhereHas('areasSupervisadas', fn (Builder $a) => $a->whereIn('areas.id', $areas)));

        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador => $base,
            Rol::Supervisor => $deAreas($base, $actor->idsAreasSupervisadas() ?: [0]),
            Rol::Auditor => $deAreas($base, Proceso::query()->whereIn('id', $actor->consultaProcesosAsignados())->select('area_id')),
            Rol::Operador => $base->where(fn (Builder $q) => $q->where('users.id', $actor->id)
                ->orWhereIn('users.id', CuadrillaIntegrante::query()->whereNull('hasta')
                    ->whereIn('cuadrilla_id', CuadrillaIntegrante::query()->whereNull('hasta')->where('user_id', $actor->id)->select('cuadrilla_id'))
                    ->select('user_id'))),
            default => $base->whereRaw('1 = 0'),
        };
    }

    /** Áreas a las que pertenece una persona de campo: la suya y las que supervisa. @return list<int> */
    public static function areasDe(User $persona): array
    {
        return array_values(array_unique(array_filter([...($persona->area_id ? [(int) $persona->area_id] : []), ...$persona->idsAreasSupervisadas()])));
    }

    /** El actor es Supervisor de alguna de las áreas de la persona. */
    public static function supervisaA(User $actor, User $persona): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor
            && array_intersect(self::areasDe($persona), $actor->idsAreasSupervisadas()) !== [];
    }
}
