<?php

namespace App\Actions\Campo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Contabilidad\Jornada;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Equipos de campo, etapa 1 (docs/EQUIPOS_CAMPO_ETAPA1.md): cronómetro de trabajo.
 *
 * - Inicia quien puede ejecutar el trabajo: el responsable de la tarea (o quien la gestiona) o quien ejecuta el
 *   mantenimiento, siempre Operador o Supervisor. El Administrador no registra tiempo.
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
                $persona = User::query()->whereKey($actor->id)->lockForUpdate()->first();
                $abierto = RegistroTiempo::query()->where('abierto_user_id', $actor->id)->with(['tarea:id,descripcion', 'mantenimiento:id,codigo'])->first();
                if ($abierto !== null) {
                    $donde = $abierto->tarea?->descripcion ?? $abierto->mantenimiento?->codigo ?? 'otro trabajo';
                    throw ValidationException::withMessages(['trabajo' => "Ya tienes el cronómetro en marcha en «{$donde}». Páusalo antes de iniciar otro trabajo."]);
                }
                [$tarea, $mantenimiento] = [null, null];
                if ($tareaId !== null) {
                    $tarea = TareaTrabajo::query()->with('mantenimiento')->find($tareaId);
                    if ($tarea === null || $tarea->estado === EstadoTareaTrabajo::Completada || ! Gate::forUser($actor)->allows('avanzar', $tarea)) {
                        throw ValidationException::withMessages(['trabajo' => 'No puedes registrar tiempo en esa tarea.']);
                    }
                    $mantenimiento = $tarea->mantenimiento;
                } else {
                    $mantenimiento = Mantenimiento::query()->find($mantenimientoId);
                    if ($mantenimiento === null || ! Gate::forUser($actor)->allows('ejecutar', $mantenimiento)) {
                        throw ValidationException::withMessages(['trabajo' => 'No puedes registrar tiempo en ese mantenimiento.']);
                    }
                }

                $registro = (new RegistroTiempo)->forceFill([
                    'user_id' => $actor->id, 'tarea_trabajo_id' => $tarea?->id, 'mantenimiento_id' => $mantenimiento?->id,
                    'inicio' => now(), 'abierto_user_id' => $actor->id, 'token_envio' => $token,
                    // Plan v4: la tarifa vigente se congela en el tramo; un cambio posterior no altera su costo.
                    'tarifa_hora' => $persona?->tarifa_hora,
                ]);
                $registro->save();
                $this->auditoria->registrarTiempo('tiempo.iniciado', $registro, $actor, ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'inicio', 'estado'],
                    array_filter([
                        'user_id' => ['antes' => null, 'despues' => $actor->id],
                        'tarea_trabajo_id' => $tarea ? ['antes' => null, 'despues' => $tarea->id] : null,
                        'mantenimiento_id' => $mantenimiento ? ['antes' => null, 'despues' => $mantenimiento->id] : null,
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
            app(GestionHorasExtra::class)->recalcular((int) $registro->user_id, Jornada::dia($registro)); // C-8
            $this->auditoria->registrarTiempo('tiempo.pausado', $registro, $actor, array_values(array_filter(['fin', 'estado', $nota ? 'nota' : null])), [
                'estado' => ['antes' => 'en_curso', 'despues' => 'cerrado'],
            ]);

            return $registro;
        });
    }

    /**
     * Plan v4: horas trabajadas declaradas al registrar el avance de una tarea (trabajo hecho sin cronómetro). Crea un
     * tramo cerrado que termina ahora, con la tarifa vigente congelada. Solo Operador o Supervisor que pueden avanzar la
     * tarea y sin un cronómetro en marcha (nunca dos tramos superpuestos de la misma persona).
     */
    public function registrarHoras(User $actor, TareaTrabajo $tarea, string $horas): RegistroTiempo
    {
        if (! is_numeric($horas) || (float) $horas < 0.25 || (float) $horas > 24) {
            throw ValidationException::withMessages(['horas' => 'Las horas trabajadas van de 0.25 a 24.']);
        }
        if (! in_array($actor->puedeAcceder() ? $actor->rolDefinido() : null, [Rol::Operador, Rol::Supervisor], true)) {
            throw ValidationException::withMessages(['horas' => 'Solo el personal que ejecuta el trabajo registra sus horas.']);
        }
        $minutos = (int) round((float) $horas * 60);

        return DB::transaction(function () use ($actor, $tarea, $minutos) {
            $persona = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (RegistroTiempo::query()->where('abierto_user_id', $actor->id)->exists()) {
                throw ValidationException::withMessages(['horas' => 'Tienes el cronómetro en marcha: páusalo antes de declarar horas.']);
            }
            $tarea = TareaTrabajo::query()->with('mantenimiento')->findOrFail($tarea->id);
            if (! Gate::forUser($actor)->allows('avanzar', $tarea)) {
                throw ValidationException::withMessages(['horas' => 'No puedes registrar horas en esa tarea.']);
            }
            $fin = now();
            $registro = (new RegistroTiempo)->forceFill([
                'user_id' => $actor->id, 'tarea_trabajo_id' => $tarea->id, 'mantenimiento_id' => $tarea->mantenimiento_id,
                'inicio' => $fin->copy()->subMinutes($minutos), 'fin' => $fin, 'abierto_user_id' => null,
                'token_envio' => (string) Str::uuid(), 'tarifa_hora' => $persona?->tarifa_hora, 'nota' => 'Horas declaradas al registrar el avance.',
            ]);
            $registro->save();
            app(GestionHorasExtra::class)->recalcular((int) $registro->user_id, Jornada::dia($registro)); // C-8
            $this->auditoria->registrarTiempo('tiempo.declarado', $registro, $actor, ['user_id', 'tarea_trabajo_id', 'inicio', 'fin', 'horas', 'estado'], [
                'user_id' => ['antes' => null, 'despues' => $actor->id],
                'tarea_trabajo_id' => ['antes' => null, 'despues' => $tarea->id],
                'estado' => ['antes' => null, 'despues' => 'cerrado'],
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
            app(GestionHorasExtra::class)->recalcular((int) $registro->user_id, Jornada::dia($registro)); // C-8
            $this->auditoria->registrarTiempo('tiempo.anulado', $registro, $actor, ['estado', 'motivo'], [
                'estado' => ['antes' => 'cerrado', 'despues' => 'anulado'],
            ]);

            return $registro;
        });
    }
}
