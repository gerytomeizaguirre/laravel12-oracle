<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\ActoDesignacion;
use App\Enums\CausaRevocacionDesignacion;
use App\Enums\EstadoGasto;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\FacultadEconomica;
use App\Enums\Rol;
use App\Enums\TipoAutorizacion;
use App\Models\Area;
use App\Models\DesignacionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\Proceso;
use App\Models\SolicitudAutorizacion;
use App\Models\SolicitudPago;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Presupuestos\ParticipacionPresupuesto;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * D-04 §2.4. Solo el Administrador designa y revoca; solo Supervisores activos reciben designaciones.
 * - Ordinaria: Supervisor a cargo del área; si se limita a un proceso u orden, con acceso vigente a ese proceso.
 * - Excepcional (D4): Supervisor de otra área, para un acto pendiente que ya existe de una orden concreta, con la
 *   facultad que ese acto exige, vencimiento y motivo. No toca `proceso_usuario`.
 * - D11: cada designación es una fila nueva con sus parámetros; nunca se sobrescribe ni se reactiva.
 * El Form Request valida el formato; esta Action revalida todo con las filas bloqueadas.
 */
class GestionarDesignacionEconomica
{
    /** Margen técnico para el desfase entre el reloj del formulario y el del servidor; no habilita retroactividad. */
    public const MARGEN_INICIO_MINUTOS = 5;

    public function __construct(private RegistrarAuditoria $auditoria, private RevocarDesignacionesEconomicas $revocaciones,
        private ParticipacionPresupuesto $participacion) {}

    public function designar(User $actor, array $datos): DesignacionEconomica
    {
        $v = Validator::make($datos, self::reglas())->validate();

        return DB::transaction(function () use ($actor, $v) {
            $this->autorizarAdministrador($actor);
            $area = Area::query()->lockForUpdate()->findOrFail($v['area_id']);
            $usuario = User::query()->lockForUpdate()->findOrFail($v['user_id']);
            if (! $area->activo || ! $usuario->activo || $usuario->rolDefinido() !== Rol::Supervisor) {
                throw ValidationException::withMessages(['user_id' => 'Se requiere un área activa y un Supervisor activo.']);
            }
            $this->validarVigencia($v);
            $facultad = FacultadEconomica::from($v['facultad']);
            $excepcional = (bool) $v['excepcional'];
            $orden = isset($v['operacion_id']) ? Operacion::query()->lockForUpdate()->findOrFail($v['operacion_id']) : null;
            if ($orden && ((int) $orden->area_id !== (int) $area->id || $orden->estado->terminal())) {
                throw ValidationException::withMessages(['operacion_id' => 'La orden no pertenece al área o ya está cerrada.']);
            }

            if ($excepcional) {
                [$procesoId, $acto, $actoId, $actoVersion] = $this->validarExcepcion($usuario, $area, $orden, $facultad, $v);
                $clave = implode('|', ['excepcional', $usuario->id, $facultad->value, $acto->value, $actoId, $actoVersion ?? '-']);
            } else {
                $procesoId = $this->validarOrdinaria($usuario, $area, $orden, $v);
                [$acto, $actoId, $actoVersion] = [null, null, null];
                $clave = implode('|', ['ordinaria', $usuario->id, $facultad->value, $area->id, $procesoId ?? 'todos', $orden?->id ?? 'todas']);
            }

            if (DesignacionEconomica::query()->where('clave_alcance', $clave)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ya existe una designación activa con este alcance.']);
            }
            // D11: siempre una fila nueva; las designaciones anteriores conservan sus parámetros.
            $designacion = (new DesignacionEconomica)->forceFill([
                'user_id' => $usuario->id, 'facultad' => $facultad, 'area_id' => $area->id,
                'proceso_id' => $procesoId, 'operacion_id' => $orden?->id, 'clave_alcance' => $clave,
                'excepcional' => $excepcional, 'acto_tipo' => $acto, 'acto_id' => $actoId, 'acto_version' => $actoVersion,
                'vigente_desde' => $v['vigente_desde'], 'vigente_hasta' => $v['vigente_hasta'] ?? null, 'activa' => true,
            ]);
            $designacion->save();
            $designacion->eventos()->forceCreate(['actor_id' => $actor->id, 'accion' => 'designada',
                'motivo' => trim($v['motivo']), 'created_at' => now()]);
            $this->auditoria->registrar('usuario.designacion_economica_designada', $usuario, ['designacion_economica'], $actor, [
                'designacion_id' => $designacion->id, 'facultad' => $facultad->value, 'area_id' => $area->id,
                'proceso_id' => $procesoId, 'operacion_id' => $orden?->id, 'excepcional' => $excepcional,
                'acto_tipo' => $acto?->value, 'acto_id' => $actoId, 'acto_version' => $actoVersion,
                'vigente_desde' => $v['vigente_desde'], 'vigente_hasta' => $v['vigente_hasta'] ?? null,
                'designacion_activa' => ['antes' => false, 'despues' => true],
            ]);

            return $designacion;
        });
    }

    public function revocar(User $actor, DesignacionEconomica $designacion, string $motivo): DesignacionEconomica
    {
        if (mb_strlen(trim($motivo)) < 10 || mb_strlen($motivo) > 500) {
            throw ValidationException::withMessages(['motivo' => 'Indica un motivo de 10 a 500 caracteres.']);
        }

        return DB::transaction(function () use ($actor, $designacion, $motivo) {
            $this->autorizarAdministrador($actor);
            $this->revocaciones->revocar($actor, $designacion, CausaRevocacionDesignacion::Manual, $motivo);

            return $designacion->fresh();
        });
    }

    /** Reglas de formato compartidas por el Form Request y la revalidación de la Action. */
    public static function reglas(): array
    {
        return [
            'user_id' => ['required', 'integer', 'min:1'],
            'facultad' => ['required', Rule::enum(FacultadEconomica::class)],
            'area_id' => ['required', 'integer', 'min:1'],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'operacion_id' => ['nullable', 'integer', 'min:1'],
            'excepcional' => ['required', 'boolean'],
            'acto_tipo' => ['nullable', Rule::enum(ActoDesignacion::class)],
            'acto_id' => ['nullable', 'integer', 'min:1'],
            'vigente_desde' => ['required', 'date_format:Y-m-d H:i:s'],
            'vigente_hasta' => ['nullable', 'date_format:Y-m-d H:i:s', 'after:vigente_desde'],
            'motivo' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    private function validarVigencia(array $v): void
    {
        $desde = Carbon::createFromFormat('Y-m-d H:i:s', $v['vigente_desde'], 'UTC');
        if ($desde->lt(now()->subMinutes(self::MARGEN_INICIO_MINUTOS))) {
            throw ValidationException::withMessages(['vigente_desde' => 'La vigencia no puede comenzar en el pasado.']);
        }
        if (! empty($v['vigente_hasta']) && Carbon::createFromFormat('Y-m-d H:i:s', $v['vigente_hasta'], 'UTC')->lte(now())) {
            throw ValidationException::withMessages(['vigente_hasta' => 'La vigencia debe terminar en el futuro.']);
        }
    }

    private function validarOrdinaria(User $usuario, Area $area, ?Operacion $orden, array $v): ?int
    {
        if (! empty($v['acto_tipo']) || ! empty($v['acto_id'])) {
            throw ValidationException::withMessages(['acto_tipo' => 'Solo una designación excepcional identifica un acto.']);
        }
        if (! $usuario->supervisaArea($area)) {
            throw ValidationException::withMessages(['user_id' => 'El Supervisor no está a cargo de esta área.']);
        }
        $procesoId = isset($v['proceso_id']) ? (int) $v['proceso_id'] : null;
        if ($procesoId !== null) {
            $proceso = Proceso::query()->lockForUpdate()->findOrFail($procesoId);
            if (! $proceso->activo || (int) $proceso->area_id !== (int) $area->id) {
                throw ValidationException::withMessages(['proceso_id' => 'El proceso no corresponde al área o está inactivo.']);
            }
            if (! $usuario->tieneProcesoAsignado($procesoId)) {
                throw ValidationException::withMessages(['proceso_id' => 'El Supervisor no tiene asignado este proceso.']);
            }
        }
        if ($orden && (($procesoId !== null && (int) $orden->proceso_id !== $procesoId) || ! $orden->procesoAlAlcance($usuario))) {
            throw ValidationException::withMessages(['operacion_id' => 'La orden no corresponde al alcance del Supervisor.']);
        }

        return $procesoId;
    }

    /** @return array{0: ?int, 1: ActoDesignacion, 2: int, 3: ?int} */
    private function validarExcepcion(User $usuario, Area $area, ?Operacion $orden, FacultadEconomica $facultad, array $v): array
    {
        if ($orden === null || empty($v['acto_tipo']) || empty($v['acto_id']) || empty($v['vigente_hasta'])) {
            throw ValidationException::withMessages(['excepcional' => 'Una excepción requiere orden, acto pendiente identificado y vencimiento.']);
        }
        if (! empty($v['proceso_id']) && (int) $v['proceso_id'] !== (int) $orden->proceso_id) {
            throw ValidationException::withMessages(['proceso_id' => 'La excepción se limita al acto de la orden indicada.']);
        }
        if ($usuario->supervisaArea($area)) {
            throw ValidationException::withMessages(['excepcional' => 'La excepción entre áreas no corresponde a un Supervisor del área.']);
        }
        $acto = ActoDesignacion::from($v['acto_tipo']);
        if ($acto->facultad() !== $facultad) {
            throw ValidationException::withMessages(['facultad' => "El acto «{$acto->etiqueta()}» exige la facultad «{$acto->facultad()->etiqueta()}»."]);
        }
        [$actoVersion, $participantes] = $this->actoPendiente($orden, $acto, (int) $v['acto_id']);
        // D5: nadie recibe una excepción para decidir un acto en el que participó.
        if (in_array((int) $usuario->id, $participantes, true)) {
            throw ValidationException::withMessages(['user_id' => 'Esta persona participó en el acto y no puede decidirlo.']);
        }

        return [$orden->proceso_id === null ? null : (int) $orden->proceso_id, $acto, (int) $v['acto_id'], $actoVersion];
    }

    /** @return array{0: ?int, 1: list<int>} versión del acto (gastos) y personas que participaron en él. */
    private function actoPendiente(Operacion $orden, ActoDesignacion $acto, int $actoId): array
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $orden->id)->lockForUpdate()->first();
        $noPendiente = ValidationException::withMessages(['acto_id' => 'El acto no existe en esta orden o ya no está pendiente.']);
        if ($presupuesto === null) {
            throw $noPendiente;
        }

        return match ($acto) {
            ActoDesignacion::SolicitudPresupuestaria => (function () use ($orden, $actoId, $noPendiente) {
                $solicitud = SolicitudAutorizacion::query()->whereKey($actoId)->where('operacion_id', $orden->id)
                    ->where('tipo', TipoAutorizacion::Presupuestaria->value)->lockForUpdate()->first();
                $ultima = $solicitud ? $orden->solicitudesAutorizacion()->where('tipo', TipoAutorizacion::Presupuestaria->value)->max('numero') : null;
                $version = $solicitud ? VersionPresupuesto::query()->where('solicitud_autorizacion_id', $solicitud->id)->first() : null;
                if (! $solicitud || $solicitud->estado !== EstadoSolicitudAutorizacion::Pendiente || (int) $ultima !== (int) $solicitud->numero || ! $version) {
                    throw $noPendiente;
                }

                return [null, [(int) $solicitud->solicitada_por_id, ...$this->participacion->participantes($version)]];
            })(),
            ActoDesignacion::ConfirmacionGasto => (function () use ($presupuesto, $actoId, $noPendiente) {
                $gasto = Gasto::query()->whereKey($actoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->first();
                if (! $gasto || $gasto->estado !== EstadoGasto::Borrador) {
                    throw $noPendiente;
                }

                return [(int) $gasto->version, [(int) $gasto->creado_por_id]];
            })(),
            ActoDesignacion::SolicitudPago => (function () use ($presupuesto, $actoId, $noPendiente) {
                $solicitud = SolicitudPago::query()->whereKey($actoId)->lockForUpdate()->first();
                $pago = $solicitud ? Pago::query()->whereKey($solicitud->pago_id)->where('presupuesto_id', $presupuesto->id)->first() : null;
                if (! $solicitud || ! $pago || $solicitud->estado !== 'solicitada' || $solicitud->abierta_pago_id === null) {
                    throw $noPendiente;
                }

                return [null, [(int) $solicitud->solicitado_por_id, (int) $pago->creado_por_id]];
            })(),
        };
    }

    private function autorizarAdministrador(User $actor): void
    {
        if (! $actor->activo || ! $actor->tienePermiso('usuarios.administrar') || $actor->rolDefinido() !== Rol::Administrador) {
            throw new AuthorizationException('No puedes administrar designaciones económicas.');
        }
    }
}
