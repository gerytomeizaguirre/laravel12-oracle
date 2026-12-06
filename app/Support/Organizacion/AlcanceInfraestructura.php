<?php

namespace App\Support\Organizacion;

use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\PrestamoOperador;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Versión reducida, etapa 1 (docs/SIGO_VERSION_REDUCIDA.md §3–§4): alcance de cada cuenta sobre las infraestructuras
 * críticas, que reemplaza a áreas, subáreas y procesos.
 *
 * - Supervisor: gestiona las infraestructuras de las que es titular, salvo mientras otro lo sustituye, y las que tiene
 *   a cargo como sustituto vigente. Durante una sustitución las facultades pasan al sustituto; el titular conserva la
 *   consulta.
 * - Supervisor financiero: consulta todas (gestiona el presupuesto); nunca es titular ni sustituto.
 * - Operador: su infraestructura base o, durante un préstamo vigente, solo la de destino.
 * - Administrador y Auditor: consultan todas.
 */
class AlcanceInfraestructura
{
    public const ZONA = 'America/Tegucigalpa';

    /** Fecha civil de la organización (AAAA-MM-DD). */
    public static function hoy(): string
    {
        return CarbonImmutable::now(self::ZONA)->toDateString();
    }

    /** @return list<int> infraestructuras cuyas facultades de Supervisor ejerce hoy la cuenta. */
    public function gestionadas(User $usuario): array
    {
        if (! $usuario->activo || $usuario->rol !== Rol::Supervisor->value || $usuario->supervisor_financiero) {
            return [];
        }
        $sustituidas = SustitucionSupervisor::query()->vigentes()->pluck('infraestructura_id');
        $propias = InfraestructuraCritica::query()->where('supervisor_id', $usuario->id)
            ->whereNotIn('id', $sustituidas)->pluck('id');
        $comoSustituto = SustitucionSupervisor::query()->vigentes()->where('sustituto_id', $usuario->id)->pluck('infraestructura_id');

        return $propias->merge($comoSustituto)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    public function gestiona(User $usuario, InfraestructuraCritica|int $infraestructura): bool
    {
        $id = $infraestructura instanceof InfraestructuraCritica ? $infraestructura->id : $infraestructura;

        return in_array($id, $this->gestionadas($usuario), true);
    }

    /** Préstamo vigente del operador, si lo hay. */
    public function prestamoVigente(User $operador): ?PrestamoOperador
    {
        return PrestamoOperador::query()->vigentes()->where('operador_id', $operador->id)->first();
    }

    /** @return list<int> infraestructuras donde trabaja hoy el operador: su base, o el destino de un préstamo vigente. */
    public function deTrabajo(User $operador): array
    {
        if (! $operador->activo || $operador->rol !== Rol::Operador->value) {
            return [];
        }
        $prestamo = $this->prestamoVigente($operador);
        if ($prestamo !== null) {
            return [(int) $prestamo->destino_id];
        }

        return $operador->infraestructura_base_id === null ? [] : [(int) $operador->infraestructura_base_id];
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
            Rol::Supervisor => $usuario->supervisor_financiero ? null
                : collect($this->gestionadas($usuario))
                    ->merge(InfraestructuraCritica::query()->where('supervisor_id', $usuario->id)->pluck('id'))
                    ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all(),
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

    /** Supervisor que hoy ejerce las facultades sobre la infraestructura: el sustituto vigente o, si no, el titular. */
    public function supervisorEnFunciones(InfraestructuraCritica $infraestructura): ?User
    {
        $sustitucion = SustitucionSupervisor::query()->vigentes()->where('infraestructura_id', $infraestructura->id)->with('sustituto')->first();

        return $sustitucion?->sustituto ?? $infraestructura->supervisor;
    }
}
