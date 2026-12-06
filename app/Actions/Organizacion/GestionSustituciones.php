<?php

namespace App\Actions\Organizacion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sustitución temporal del Supervisor titular (opción B, docs/SIGO_VERSION_REDUCIDA.md §5). La designa el
 * Administrador con fecha de inicio, fecha de fin y motivo; el sustituto es otro Supervisor activo que no es el
 * financiero. Vence sola; el Administrador puede prorrogarla o terminarla antes. No se solapan dos en una
 * infraestructura. Todo queda en la auditoría.
 */
class GestionSustituciones
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function designar(User $actor, InfraestructuraCritica $infraestructura, int $sustitutoId, string $inicio, string $fin, string $motivo): SustitucionSupervisor
    {
        $this->exigirAdministrador($actor);

        return DB::transaction(function () use ($actor, $infraestructura, $sustitutoId, $inicio, $fin, $motivo) {
            $infraestructura = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            if ($infraestructura->supervisor_id === null) {
                throw ValidationException::withMessages(['sustituto_id' => 'La infraestructura no tiene Supervisor titular: designa primero al responsable.']);
            }
            $sustituto = User::query()->find($sustitutoId);
            if ($sustituto === null || ! $sustituto->activo || $sustituto->rol !== Rol::Supervisor->value || $sustituto->supervisor_financiero) {
                throw ValidationException::withMessages(['sustituto_id' => 'El sustituto debe ser un Supervisor activo que no sea el Supervisor financiero.']);
            }
            if ($sustituto->id === (int) $infraestructura->supervisor_id) {
                throw ValidationException::withMessages(['sustituto_id' => 'El sustituto no puede ser el mismo titular.']);
            }
            [$desde, $hasta] = $this->periodo($inicio, $fin);
            $solapa = SustitucionSupervisor::query()->where('infraestructura_id', $infraestructura->id)->whereNull('terminada_at')
                ->where('inicio', '<', $hasta)->where('fin', '>', $desde)->exists();
            if ($solapa) {
                throw ValidationException::withMessages(['inicio' => 'Ya hay una sustitución en ese período para esta infraestructura.']);
            }
            $sustitucion = new SustitucionSupervisor;
            $sustitucion->forceFill(['infraestructura_id' => $infraestructura->id, 'titular_id' => $infraestructura->supervisor_id,
                'sustituto_id' => $sustituto->id, 'inicio' => $desde, 'fin' => $hasta, 'motivo' => trim($motivo), 'designado_por_id' => $actor->id])->save();
            $this->auditoria->registrarOrganizacionInfraestructura('sustitucion.designada', 'sustitucion_supervisor', $sustitucion->id, $actor, $sustituto,
                ['sustituto_id', 'inicio', 'fin', 'motivo'], ['infraestructura_id' => $infraestructura->id, 'titular_id' => (int) $infraestructura->supervisor_id,
                    'sustituto_id' => $sustituto->id, 'inicio' => $desde->toIso8601String(), 'fin' => $hasta->toIso8601String()]);

            return $sustitucion;
        });
    }

    public function prorrogar(User $actor, SustitucionSupervisor $sustitucion, string $nuevoFin): void
    {
        $this->exigirAdministrador($actor);
        DB::transaction(function () use ($actor, $sustitucion, $nuevoFin) {
            $sustitucion = SustitucionSupervisor::query()->lockForUpdate()->findOrFail($sustitucion->id);
            if ($sustitucion->terminada_at !== null || $sustitucion->fin->lte(now())) {
                throw ValidationException::withMessages(['fin' => 'Solo se prorroga una sustitución que no ha terminado.']);
            }
            [, $hasta] = $this->periodo($sustitucion->inicio->toIso8601String(), $nuevoFin);
            if ($hasta->lte($sustitucion->fin)) {
                throw ValidationException::withMessages(['fin' => 'La prórroga debe terminar después del fin actual.']);
            }
            $solapa = SustitucionSupervisor::query()->where('infraestructura_id', $sustitucion->infraestructura_id)->whereKeyNot($sustitucion->id)
                ->whereNull('terminada_at')->where('inicio', '<', $hasta)->where('fin', '>', $sustitucion->fin)->exists();
            if ($solapa) {
                throw ValidationException::withMessages(['fin' => 'La prórroga se solaparía con otra sustitución programada.']);
            }
            $anterior = $sustitucion->fin;
            $sustitucion->forceFill(['fin' => $hasta])->save();
            $this->auditoria->registrarOrganizacionInfraestructura('sustitucion.prorrogada', 'sustitucion_supervisor', $sustitucion->id, $actor, null,
                ['fin'], ['fin' => ['antes' => $anterior->toIso8601String(), 'despues' => $hasta->toIso8601String()]]);
        });
    }

    public function terminar(User $actor, SustitucionSupervisor $sustitucion, string $motivo): void
    {
        $this->exigirAdministrador($actor);
        DB::transaction(function () use ($actor, $sustitucion, $motivo) {
            $sustitucion = SustitucionSupervisor::query()->lockForUpdate()->findOrFail($sustitucion->id);
            if ($sustitucion->terminada_at !== null || $sustitucion->fin->lte(now())) {
                throw ValidationException::withMessages(['motivo_termino' => 'La sustitución ya terminó.']);
            }
            if (mb_strlen(trim($motivo)) < 5) {
                throw ValidationException::withMessages(['motivo_termino' => 'Indica el motivo del término anticipado.']);
            }
            $sustitucion->forceFill(['terminada_at' => now(), 'terminada_por_id' => $actor->id, 'motivo_termino' => trim($motivo)])->save();
            $this->auditoria->registrarOrganizacionInfraestructura('sustitucion.terminada', 'sustitucion_supervisor', $sustitucion->id, $actor, null,
                ['terminada_at'], ['terminada_at' => now()->toIso8601String()]);
        });
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} período en UTC; el fin debe ser posterior al inicio y al momento actual. */
    private function periodo(string $inicio, string $fin): array
    {
        try {
            $desde = CarbonImmutable::parse($inicio, AlcanceInfraestructura::ZONA)->utc();
            $hasta = CarbonImmutable::parse($fin, AlcanceInfraestructura::ZONA)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['inicio' => 'Indica fechas válidas.']);
        }
        if ($hasta->lte($desde)) {
            throw ValidationException::withMessages(['fin' => 'El fin debe ser posterior al inicio.']);
        }
        if ($hasta->lte(now())) {
            throw ValidationException::withMessages(['fin' => 'El fin debe ser posterior al momento actual.']);
        }

        return [$desde, $hasta];
    }

    private function exigirAdministrador(User $actor): void
    {
        if (! $actor->activo || $actor->rol !== Rol::Administrador->value) {
            throw new AuthorizationException('Solo el Administrador designa sustituciones.');
        }
    }
}
