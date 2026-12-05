<?php

namespace App\Actions\Campo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\Cuadrilla;
use App\Models\CuadrillaIntegrante;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Equipos de campo, etapa 2 (docs/EQUIPOS_CAMPO_ETAPA2.md): cuadrillas de un área, integrantes y líder.
 *
 * - Las crea y gestiona un Supervisor del área. Código permanente; el área no cambia.
 * - Integrante: Operador del área o Supervisor que la supervisa, activo y, si la cuadrilla tiene proceso, con ese
 *   proceso asignado. Una persona integra una sola cuadrilla a la vez (restricción única `vigente_user_id`).
 * - Retirar cierra la pertenencia con fecha; nunca se borra. Hay como máximo un líder vigente.
 * - Solo se inactiva una cuadrilla sin integrantes vigentes.
 */
class GestionCuadrillas
{
    public const PATRON_CODIGO = '/^[A-Z0-9](?:[A-Z0-9-]{0,18}[A-Z0-9])?$/';

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  codigo, nombre, area_id, proceso_id, token_envio */
    public function crear(User $actor, array $datos): Cuadrilla
    {
        Gate::forUser($actor)->authorize('create', Cuadrilla::class);
        $token = $this->token($datos);
        $codigo = is_string($datos['codigo'] ?? null) ? mb_strtoupper(trim($datos['codigo'])) : '';
        if (! preg_match(self::PATRON_CODIGO, $codigo)) {
            throw ValidationException::withMessages(['codigo' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones, sin empezar ni terminar en guion.']);
        }
        $nombre = $this->nombre($datos);
        $areaId = $this->id($datos['area_id'] ?? null);
        $area = $areaId === null ? null : Area::query()->where('activo', true)->find($areaId);
        if ($area === null || ! $actor->supervisaArea($area->id)) {
            throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa que supervises.']);
        }
        $procesoId = $this->proceso($datos, (int) $area->id);

        try {
            return DB::transaction(function () use ($actor, $token, $codigo, $nombre, $area, $procesoId) {
                $previa = Cuadrilla::query()->where('token_envio', $token)->first();
                if ($previa !== null) {
                    return (int) $previa->creado_por_id === $actor->id ? $previa : $this->tokenUsado();
                }
                if (Cuadrilla::query()->where('codigo', $codigo)->exists()) {
                    throw ValidationException::withMessages(['codigo' => 'Ya existe una cuadrilla con ese código.']);
                }
                $cuadrilla = (new Cuadrilla)->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'area_id' => $area->id, 'proceso_id' => $procesoId,
                    'activo' => true, 'version' => 1, 'token_envio' => $token, 'creado_por_id' => $actor->id]);
                $cuadrilla->save();
                $this->auditoria->registrarCampo('cuadrilla.creada', $cuadrilla, $actor, ['codigo', 'nombre', 'area_id', 'proceso_id', 'activo'], array_filter([
                    'codigo' => ['antes' => null, 'despues' => $codigo], 'area_id' => ['antes' => null, 'despues' => $area->id],
                    'proceso_id' => $procesoId ? ['antes' => null, 'despues' => $procesoId] : null, 'activo' => ['antes' => null, 'despues' => true],
                ]));

                return $cuadrilla;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe una cuadrilla con ese código, o el envío ya se registró.']);
        }
    }

    /** @param  array<string, mixed>  $datos  nombre, proceso_id, version */
    public function actualizar(User $actor, Cuadrilla $cuadrilla, array $datos): Cuadrilla
    {
        $nombre = $this->nombre($datos);

        return DB::transaction(function () use ($actor, $cuadrilla, $datos, $nombre) {
            $cuadrilla = Cuadrilla::query()->lockForUpdate()->findOrFail($cuadrilla->id);
            Gate::forUser($actor)->authorize('gestionar', $cuadrilla);
            $this->version($cuadrilla, $datos);
            $procesoId = $this->proceso($datos, (int) $cuadrilla->area_id);
            if ($procesoId !== null && $procesoId !== ($cuadrilla->proceso_id === null ? null : (int) $cuadrilla->proceso_id)) {
                $sinProceso = $cuadrilla->vigentes()->with('usuario')->get()->reject(fn (CuadrillaIntegrante $i) => $i->usuario?->tieneProcesoAsignado($procesoId));
                if ($sinProceso->isNotEmpty()) {
                    throw ValidationException::withMessages(['proceso_id' => 'Hay integrantes sin ese proceso asignado: '.$sinProceso->map(fn ($i) => $i->usuario?->name)->implode(', ').'.']);
                }
            }
            $antes = ['nombre' => $cuadrilla->nombre, 'proceso_id' => $cuadrilla->proceso_id];
            $cuadrilla->forceFill(['nombre' => $nombre, 'proceso_id' => $procesoId, 'version' => $cuadrilla->version + 1])->save();
            $cambios = array_keys(array_filter(['nombre' => $antes['nombre'] !== $nombre, 'proceso_id' => (int) $antes['proceso_id'] !== (int) $procesoId]));
            $this->auditoria->registrarCampo('cuadrilla.actualizada', $cuadrilla, $actor, [...$cambios, 'version'], array_filter([
                'proceso_id' => in_array('proceso_id', $cambios, true) ? ['antes' => $antes['proceso_id'], 'despues' => $procesoId] : null,
                'version' => ['antes' => $cuadrilla->version - 1, 'despues' => $cuadrilla->version],
            ]));

            return $cuadrilla;
        });
    }

    public function cambiarEstado(User $actor, Cuadrilla $cuadrilla, bool $activo): Cuadrilla
    {
        return DB::transaction(function () use ($actor, $cuadrilla, $activo) {
            $cuadrilla = Cuadrilla::query()->lockForUpdate()->findOrFail($cuadrilla->id);
            Gate::forUser($actor)->authorize('gestionar', $cuadrilla);
            if (! $activo && $cuadrilla->vigentes()->exists()) {
                throw ValidationException::withMessages(['activo' => 'Retira primero a los integrantes: una cuadrilla inactiva no tiene personal vigente.']);
            }
            if ($cuadrilla->activo !== $activo) {
                $cuadrilla->forceFill(['activo' => $activo, 'version' => $cuadrilla->version + 1])->save();
                $this->auditoria->registrarCampo($activo ? 'cuadrilla.reactivada' : 'cuadrilla.inactivada', $cuadrilla, $actor, ['activo'],
                    ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
            }

            return $cuadrilla;
        });
    }

    public function agregar(User $actor, Cuadrilla $cuadrilla, mixed $userId, bool $lider): CuadrillaIntegrante
    {
        try {
            return DB::transaction(function () use ($actor, $cuadrilla, $userId, $lider) {
                $cuadrilla = Cuadrilla::query()->lockForUpdate()->findOrFail($cuadrilla->id);
                Gate::forUser($actor)->authorize('gestionar', $cuadrilla);
                if (! $cuadrilla->activo) {
                    throw ValidationException::withMessages(['user_id' => 'La cuadrilla está inactiva.']);
                }
                $id = $this->id($userId);
                $persona = $id === null ? null : User::query()->find($id);
                if ($persona === null || ! $this->elegible($persona, $cuadrilla)) {
                    throw ValidationException::withMessages(['user_id' => 'Elige un operador del área o un supervisor que la supervise, activo'
                        .($cuadrilla->proceso_id ? ' y con el proceso de la cuadrilla asignado' : '').'.']);
                }
                $actual = CuadrillaIntegrante::query()->where('vigente_user_id', $persona->id)->with('cuadrilla:id,codigo')->first();
                if ($actual !== null) {
                    throw ValidationException::withMessages(['user_id' => "{$persona->name} ya integra la cuadrilla {$actual->cuadrilla?->codigo}: retíralo de ella primero."]);
                }
                if ($lider) {
                    $this->quitarLider($cuadrilla);
                }
                $integrante = (new CuadrillaIntegrante)->forceFill(['cuadrilla_id' => $cuadrilla->id, 'user_id' => $persona->id, 'lider' => $lider,
                    'desde' => now(), 'vigente_user_id' => $persona->id, 'agregado_por_id' => $actor->id]);
                $integrante->save();
                $this->auditoria->registrarCampo('cuadrilla.integrante_agregado', $cuadrilla, $actor, array_values(array_filter(['integrante', 'user_id', $lider ? 'lider' : null])),
                    array_filter(['user_id' => ['antes' => null, 'despues' => $persona->id], 'lider' => $lider ? ['antes' => false, 'despues' => true] : null]));

                return $integrante;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['user_id' => 'Esa persona ya integra otra cuadrilla. Actualiza la página.']);
        }
    }

    public function retirar(User $actor, CuadrillaIntegrante $integrante): CuadrillaIntegrante
    {
        return DB::transaction(function () use ($actor, $integrante) {
            $cuadrilla = Cuadrilla::query()->lockForUpdate()->findOrFail($integrante->cuadrilla_id);
            Gate::forUser($actor)->authorize('gestionar', $cuadrilla);
            $integrante = CuadrillaIntegrante::query()->lockForUpdate()->findOrFail($integrante->id);
            if ($integrante->hasta !== null) {
                throw ValidationException::withMessages(['integrante' => 'Esa persona ya fue retirada de la cuadrilla.']);
            }
            $integrante->forceFill(['hasta' => now(), 'vigente_user_id' => null, 'lider' => false, 'retirado_por_id' => $actor->id])->save();
            $this->auditoria->registrarCampo('cuadrilla.integrante_retirado', $cuadrilla, $actor, ['integrante', 'user_id'],
                ['user_id' => ['antes' => $integrante->user_id, 'despues' => null]]);

            return $integrante;
        });
    }

    public function designarLider(User $actor, CuadrillaIntegrante $integrante): CuadrillaIntegrante
    {
        return DB::transaction(function () use ($actor, $integrante) {
            $cuadrilla = Cuadrilla::query()->lockForUpdate()->findOrFail($integrante->cuadrilla_id);
            Gate::forUser($actor)->authorize('gestionar', $cuadrilla);
            $integrante = CuadrillaIntegrante::query()->lockForUpdate()->findOrFail($integrante->id);
            if ($integrante->hasta !== null) {
                throw ValidationException::withMessages(['integrante' => 'Solo un integrante vigente puede ser líder.']);
            }
            $this->quitarLider($cuadrilla);
            $integrante->forceFill(['lider' => true])->save();
            $this->auditoria->registrarCampo('cuadrilla.lider_designado', $cuadrilla, $actor, ['lider', 'user_id'],
                ['user_id' => ['antes' => null, 'despues' => $integrante->user_id], 'lider' => ['antes' => false, 'despues' => true]]);

            return $integrante;
        });
    }

    private function elegible(User $persona, Cuadrilla $cuadrilla): bool
    {
        $areaId = (int) $cuadrilla->area_id;
        $delArea = match ($persona->puedeAcceder() ? $persona->rolDefinido() : null) {
            Rol::Operador => (int) $persona->area_id === $areaId,
            Rol::Supervisor => $persona->supervisaArea($areaId),
            default => false,
        };

        return $delArea && ($cuadrilla->proceso_id === null || $persona->tieneProcesoAsignado((int) $cuadrilla->proceso_id));
    }

    private function quitarLider(Cuadrilla $cuadrilla): void
    {
        CuadrillaIntegrante::query()->where('cuadrilla_id', $cuadrilla->id)->whereNull('hasta')->where('lider', true)->update(['lider' => false, 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $datos */
    private function proceso(array $datos, int $areaId): ?int
    {
        $id = $this->id($datos['proceso_id'] ?? null);
        if ($id !== null && ! Proceso::query()->whereKey($id)->where('area_id', $areaId)->where('activo', true)->exists()) {
            throw ValidationException::withMessages(['proceso_id' => 'El proceso debe estar activo y pertenecer al área de la cuadrilla.']);
        }

        return $id;
    }

    /** @param  array<string, mixed>  $datos */
    private function nombre(array $datos): string
    {
        $nombre = is_string($datos['nombre'] ?? null) ? trim($datos['nombre']) : '';
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 150) {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre de la cuadrilla (de 3 a 150 caracteres).']);
        }

        return $nombre;
    }

    /** @param  array<string, mixed>  $datos */
    private function version(Cuadrilla $cuadrilla, array $datos): void
    {
        if ((string) ($datos['version'] ?? '') !== (string) $cuadrilla->version) {
            throw ValidationException::withMessages(['version' => 'Otra persona modificó la cuadrilla mientras la editabas. Revisa los datos actuales.']);
        }
    }

    /** @param  array<string, mixed>  $datos */
    private function token(array $datos): string
    {
        return is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
    }

    private function tokenUsado(): never
    {
        throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
    }

    private function id(mixed $valor): ?int
    {
        return is_int($valor) || (is_string($valor) && ctype_digit($valor) && $valor !== '') ? (int) $valor : null;
    }
}
