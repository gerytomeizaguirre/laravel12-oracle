<?php

namespace App\Actions\Campo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Inspecciones\PermisoTrabajo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Equipos de campo, etapa 1 (docs/EQUIPOS_CAMPO_ETAPA1.md): cronómetro de trabajo.
 *
 * - Inicia quien puede ejecutar el trabajo: el responsable de la tarea (o quien la gestiona) o quien ejecuta el
 *   mantenimiento, siempre Operador o Supervisor. El Administrador y el Auditor no registran tiempo.
 * - Una persona tiene como máximo un tramo en curso (fila de usuario bloqueada y restricción única en la base).
 * - Pausar cierra el tramo; reanudar abre uno nuevo. El cronómetro no cambia el estado del trabajo.
 * - Un tramo cerrado no se edita: lo anula, con motivo, un Supervisor del área distinto de quien lo registró.
 */
class GestionRegistrosTiempo
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  tarea_trabajo_id | mantenimiento_id, token_envio */
    public function iniciar(User $actor, array $datos): RegistroTiempo
    {
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        if (! in_array($actor->puedeAcceder() ? $actor->rolDefinido() : null, [Rol::Operador, Rol::Supervisor], true)) {
            abort(403);
        }
        $id = fn (string $campo): ?int => is_string($datos[$campo] ?? null) && ctype_digit($datos[$campo]) ? (int) $datos[$campo]
            : (is_int($datos[$campo] ?? null) ? $datos[$campo] : null);
        [$tareaId, $mantenimientoId] = [$id('tarea_trabajo_id'), $id('mantenimiento_id')];
        if (($tareaId === null) === ($mantenimientoId === null)) {
            throw ValidationException::withMessages(['trabajo' => 'Elige una tarea o un mantenimiento.']);
        }

        try {
            return DB::transaction(function () use ($actor, $token, $tareaId, $mantenimientoId) {
                $previo = RegistroTiempo::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->user_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página.']);
                }
                // Serializa los cronómetros de la persona: nunca dos tramos en curso a la vez.
                User::query()->whereKey($actor->id)->lockForUpdate()->first();
                $abierto = RegistroTiempo::query()->where('abierto_user_id', $actor->id)->with(['tarea:id,descripcion', 'mantenimiento:id,codigo'])->first();
                if ($abierto !== null) {
                    $donde = $abierto->tarea?->descripcion ?? $abierto->mantenimiento?->codigo ?? 'otro trabajo';
                    throw ValidationException::withMessages(['trabajo' => "Ya tienes el cronómetro en marcha en «{$donde}». Páusalo antes de iniciar otro trabajo."]);
                }
                [$tarea, $mantenimiento, $proyectoId] = [null, null, null];
                if ($tareaId !== null) {
                    $tarea = TareaTrabajo::query()->with('mantenimiento')->find($tareaId);
                    if ($tarea === null || $tarea->estado === EstadoTareaTrabajo::Completada || ! Gate::forUser($actor)->allows('avanzar', $tarea)) {
                        throw ValidationException::withMessages(['trabajo' => 'No puedes registrar tiempo en esa tarea.']);
                    }
                    $mantenimiento = $tarea->mantenimiento;
                    $proyectoId = $tarea->proyecto_id === null ? null : (int) $tarea->proyecto_id;
                } else {
                    $mantenimiento = Mantenimiento::query()->find($mantenimientoId);
                    if ($mantenimiento === null || ! Gate::forUser($actor)->allows('ejecutar', $mantenimiento)) {
                        throw ValidationException::withMessages(['trabajo' => 'No puedes registrar tiempo en ese mantenimiento.']);
                    }
                }

                // Permiso de trabajo (D-36): registrar tiempo también es empezar el trabajo.
                if ($mantenimiento !== null && ! PermisoTrabajo::estado($mantenimiento)['cumple']) {
                    throw ValidationException::withMessages(['trabajo' => 'Falta el permiso de trabajo conforme de '.$mantenimiento->codigo.': regístralo desde la ficha del mantenimiento antes de iniciar.']);
                }
                $registro = (new RegistroTiempo)->forceFill([
                    'user_id' => $actor->id, 'tarea_trabajo_id' => $tarea?->id, 'mantenimiento_id' => $mantenimiento?->id, 'proyecto_id' => $proyectoId,
                    'inicio' => now(), 'abierto_user_id' => $actor->id, 'token_envio' => $token,
                ]);
                $registro->save();
                $this->auditoria->registrarTiempo('tiempo.iniciado', $registro, $actor, ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'proyecto_id', 'inicio', 'estado'],
                    array_filter([
                        'user_id' => ['antes' => null, 'despues' => $actor->id],
                        'tarea_trabajo_id' => $tarea ? ['antes' => null, 'despues' => $tarea->id] : null,
                        'mantenimiento_id' => $mantenimiento ? ['antes' => null, 'despues' => $mantenimiento->id] : null,
                        'proyecto_id' => $proyectoId ? ['antes' => null, 'despues' => $proyectoId] : null,
                        'estado' => ['antes' => null, 'despues' => 'en_curso'],
                    ]));

                return $registro;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['trabajo' => 'Ya tienes el cronómetro en marcha en otro trabajo. Actualiza la página.']);
        }
    }

    public function pausar(User $actor, RegistroTiempo $registro, ?string $nota): RegistroTiempo
    {
        $nota = is_string($nota) && trim($nota) !== '' ? trim($nota) : null;
        if ($nota !== null && mb_strlen($nota) > 500) {
            throw ValidationException::withMessages(['nota' => 'La nota admite hasta 500 caracteres.']);
        }

        return DB::transaction(function () use ($actor, $registro, $nota) {
            $registro = RegistroTiempo::query()->lockForUpdate()->findOrFail($registro->id);
            Gate::forUser($actor)->authorize('pausar', $registro);
            $registro->forceFill(['fin' => now(), 'abierto_user_id' => null, 'nota' => $nota])->save();
            $this->auditoria->registrarTiempo('tiempo.pausado', $registro, $actor, array_values(array_filter(['fin', 'estado', $nota ? 'nota' : null])), [
                'estado' => ['antes' => 'en_curso', 'despues' => 'cerrado'],
            ]);

            return $registro;
        });
    }

    public function anular(User $actor, RegistroTiempo $registro, ?string $motivo): RegistroTiempo
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo_anulacion' => 'Explica por qué se anula el tiempo registrado (de 10 a 1000 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $registro, $motivo) {
            $registro = RegistroTiempo::query()->lockForUpdate()->findOrFail($registro->id);
            Gate::forUser($actor)->authorize('anular', $registro);
            $registro->forceFill(['anulado_por_id' => $actor->id, 'anulado_at' => now(), 'motivo_anulacion' => $motivo])->save();
            $this->auditoria->registrarTiempo('tiempo.anulado', $registro, $actor, ['estado', 'motivo'], [
                'estado' => ['antes' => 'cerrado', 'despues' => 'anulado'],
            ]);

            return $registro;
        });
    }
}
