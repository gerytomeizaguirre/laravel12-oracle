<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\CorreccionPeriodoIndisponibilidad;
use App\Models\PeriodoIndisponibilidad;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** B-25: el activo bloqueado serializa aperturas y cierres, sin modificar su estado técnico. */
class GestionarIndisponibilidad
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function abrir(User $actor, Activo $activo, array $datos): PeriodoIndisponibilidad
    {
        try {
            return DB::transaction(function () use ($actor, $activo, $datos) {
                $activo = Activo::query()->lockForUpdate()->findOrFail($activo->id);
                Gate::forUser($actor)->authorize('abrirIndisponibilidad', $activo);
                $existente = PeriodoIndisponibilidad::query()->where('token_apertura', $datos['token_apertura'])->first();
                if ($existente) {
                    if (self::mismoId($existente->activo_id, $activo->id) && self::mismoId($existente->registrado_por_id, $actor->id)
                        && $existente->causa === $datos['causa'] && $existente->programada === (bool) $datos['programada']) {
                        return $existente;
                    }
                    throw ValidationException::withMessages(['token_apertura' => 'Este identificador ya corresponde a otra apertura.']);
                }
                if ($activo->periodosIndisponibilidad()->whereNull('fin_real_at')->exists()) {
                    throw ValidationException::withMessages(['activo' => 'El activo ya tiene un período abierto.']);
                }
                $instante = now('UTC');
                $periodo = new PeriodoIndisponibilidad;
                $periodo->forceFill([
                    'activo_id' => $activo->id, 'abierto_activo_id' => $activo->id,
                    'inicio_real_at' => $instante, 'inicio_registrado_at' => $instante,
                    'programada' => (bool) $datos['programada'], 'causa' => $datos['causa'],
                    'token_apertura' => $datos['token_apertura'], 'registrado_por_id' => $actor->id,
                ])->save();
                $this->auditoria->registrarMedicion('indisponibilidad.abierta', 'periodo_indisponibilidad', $periodo->id, $actor,
                    ['activo_id', 'inicio_real_at', 'programada'], ['activo_id' => $activo->id, 'programada' => (bool) $datos['programada']]);

                return $periodo;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['activo' => 'Otra persona abrió un período para este activo. Actualiza la página.']);
        }
    }

    public function cerrar(User $actor, Activo $activo, PeriodoIndisponibilidad $periodo, string $token): PeriodoIndisponibilidad
    {
        return DB::transaction(function () use ($actor, $activo, $periodo, $token) {
            $activo = Activo::query()->lockForUpdate()->findOrFail($activo->id);
            Gate::forUser($actor)->authorize('cerrarIndisponibilidad', $activo);
            $periodo = PeriodoIndisponibilidad::query()->lockForUpdate()->findOrFail($periodo->id);
            if (! self::mismoId($periodo->activo_id, $activo->id)) {
                abort(404);
            }
            if ($periodo->fin_real_at !== null) {
                if ($periodo->token_cierre === $token && self::mismoId($periodo->restablecido_por_id, $actor->id)) {
                    return $periodo;
                }
                throw ValidationException::withMessages(['periodo' => 'Este período ya fue cerrado.']);
            }
            $instante = now('UTC');
            if ($instante->lessThanOrEqualTo($periodo->inicio_real_at)) {
                throw ValidationException::withMessages(['periodo' => 'El restablecimiento debe ser posterior al inicio.']);
            }
            $periodo->forceFill([
                'fin_real_at' => $instante, 'fin_registrado_at' => $instante,
                'abierto_activo_id' => null, 'token_cierre' => $token, 'restablecido_por_id' => $actor->id,
            ])->save();
            $this->auditoria->registrarMedicion('indisponibilidad.cerrada', 'periodo_indisponibilidad', $periodo->id, $actor,
                ['fin_real_at', 'restablecido_por_id'], ['activo_id' => $activo->id]);

            return $periodo;
        }, attempts: 3);
    }

    public function corregir(User $actor, Activo $activo, PeriodoIndisponibilidad $periodo, array $datos): PeriodoIndisponibilidad
    {
        try {
            return DB::transaction(function () use ($actor, $activo, $periodo, $datos) {
                $activo = Activo::query()->lockForUpdate()->findOrFail($activo->id);
                Gate::forUser($actor)->authorize('corregirIndisponibilidad', $activo);
                $periodo = PeriodoIndisponibilidad::query()->lockForUpdate()->findOrFail($periodo->id);
                if (! self::mismoId($periodo->activo_id, $activo->id)) {
                    abort(404);
                }
                $anterior = CorreccionPeriodoIndisponibilidad::query()->where('token_envio', $datos['token_envio'])->first();
                if ($anterior) {
                    if (self::mismoId($anterior->periodo_indisponibilidad_id, $periodo->id) && self::mismoId($anterior->actor_id, $actor->id)
                        && $anterior->causa_nueva === $datos['causa'] && $anterior->programada_nueva === (bool) $datos['programada']) {
                        return $periodo;
                    }
                    throw ValidationException::withMessages(['token_envio' => 'Este identificador ya corresponde a otra corrección.']);
                }
                if ((int) $datos['revision'] !== $periodo->revision) {
                    throw ValidationException::withMessages(['revision' => 'El período cambió. Actualiza la página antes de corregirlo.']);
                }
                if ($periodo->causa === $datos['causa'] && $periodo->programada === (bool) $datos['programada']) {
                    throw ValidationException::withMessages(['causa' => 'Indica un cambio real para registrar la corrección.']);
                }
                (new CorreccionPeriodoIndisponibilidad)->forceFill([
                    'periodo_indisponibilidad_id' => $periodo->id, 'token_envio' => $datos['token_envio'],
                    'causa_anterior' => $periodo->causa, 'causa_nueva' => $datos['causa'],
                    'programada_anterior' => $periodo->programada, 'programada_nueva' => (bool) $datos['programada'],
                    'motivo' => $datos['motivo'], 'actor_id' => $actor->id,
                    'revision' => $periodo->revision + 1, 'created_at' => now('UTC'),
                ])->save();
                $periodo->forceFill(['causa' => $datos['causa'], 'programada' => (bool) $datos['programada'],
                    'revision' => $periodo->revision + 1])->save();
                $this->auditoria->registrarMedicion('indisponibilidad.corregida', 'periodo_indisponibilidad', $periodo->id, $actor,
                    ['causa', 'programada', 'revision'], ['activo_id' => $activo->id]);

                return $periodo;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Otra persona registró esta corrección. Actualiza la página.']);
        }
    }

    /** La misma clave BIGINT puede llegar de PDO como entero o cadena decimal; no admite coerción numérica. */
    private static function mismoId(int|string|null $primero, int|string|null $segundo): bool
    {
        return $primero !== null && $segundo !== null && (string) $primero === (string) $segundo;
    }
}
