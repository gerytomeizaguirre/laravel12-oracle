<?php

namespace App\Support\Organizacion;

use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Versión reducida (ajuste del asesor): alcance de cada cuenta sobre las infraestructuras críticas.
 *
 * - Supervisor: las infraestructuras que le asignó el Administrador (una infraestructura puede tener varios
 *   Supervisores, todos con las mismas facultades).
 * - Operador: las infraestructuras que le asignó el Administrador (puede trabajar en varias).
 * - Administrador: consulta todas.
 */
class AlcanceInfraestructura
{
    public const ZONA = 'America/Tegucigalpa';

    /** Fecha civil de la organización (AAAA-MM-DD). */
    public static function hoy(): string
    {
        return CarbonImmutable::now(self::ZONA)->toDateString();
    }

    /** @return list<int> infraestructuras que supervisa la cuenta (asignadas por el Administrador). */
    public function gestionadas(User $usuario): array
    {
        if (! $usuario->activo || $usuario->rol !== Rol::Supervisor->value) {
            return [];
        }

        return DB::table('infraestructura_supervisor')->where('user_id', $usuario->id)->orderBy('infraestructura_id')
            ->pluck('infraestructura_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function gestiona(User $usuario, InfraestructuraCritica|int $infraestructura): bool
    {
        $id = $infraestructura instanceof InfraestructuraCritica ? $infraestructura->id : $infraestructura;

        return in_array($id, $this->gestionadas($usuario), true);
    }

    /** @return list<int> infraestructuras donde trabaja el operador: las que le asignó el Administrador. */
    public function deTrabajo(User $operador): array
    {
        if (! $operador->activo || $operador->rol !== Rol::Operador->value) {
            return [];
        }

        return DB::table('infraestructura_operador')->where('user_id', $operador->id)->orderBy('infraestructura_id')
            ->pluck('infraestructura_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Infraestructuras que la cuenta puede consultar; null significa todas.
     *
     * @return list<int>|null
     */
    public function visibles(User $usuario): ?array
    {
        if (! $usuario->activo) {
            return [];
        }

        return match ($usuario->rolDefinido()) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $this->gestionadas($usuario),
            Rol::Operador => $this->deTrabajo($usuario),
            default => [],
        };
    }

    public function puedeVer(User $usuario, InfraestructuraCritica|int $infraestructura): bool
    {
        $id = $infraestructura instanceof InfraestructuraCritica ? $infraestructura->id : $infraestructura;
        $visibles = $this->visibles($usuario);

        return $visibles === null || in_array($id, $visibles, true);
    }

    /**
     * Supervisores activos de la infraestructura (destinatarios de avisos), sin la cuenta excluida.
     *
     * @return list<int>
     */
    public function idsSupervisores(InfraestructuraCritica|int|null $infraestructura, ?User $excluido = null): array
    {
        $id = $infraestructura instanceof InfraestructuraCritica ? $infraestructura->id : $infraestructura;
        if ($id === null) {
            return [];
        }

        return User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)
            ->whereIn('id', DB::table('infraestructura_supervisor')->where('infraestructura_id', $id)->select('user_id'))
            ->when($excluido, fn ($q) => $q->whereKeyNot($excluido->id))->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }
}
