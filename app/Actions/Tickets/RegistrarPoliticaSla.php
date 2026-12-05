<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Prioridad;
use App\Models\PoliticaSla;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registra una versión de la política de plazos (SLA, D-34 provisional) de una prioridad, vigente desde ahora. No se
 * aplica a tickets ya clasificados: conservan la versión vigente cuando se fijó su prioridad.
 */
class RegistrarPoliticaSla
{
    public const MAX_HORAS = 8760;

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  prioridad, horas_respuesta, horas_resolucion, motivo, token_envio */
    public function ejecutar(User $actor, array $datos): PoliticaSla
    {
        Gate::forUser($actor)->authorize('create', PoliticaSla::class);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $prioridad = Prioridad::tryFrom((string) ($datos['prioridad'] ?? '')) ?? throw ValidationException::withMessages(['prioridad' => 'Elige la prioridad.']);
        $horas = function (string $campo) use ($datos): int {
            $valor = is_string($datos[$campo] ?? null) && ctype_digit($datos[$campo]) ? (int) $datos[$campo] : (is_int($datos[$campo] ?? null) ? $datos[$campo] : 0);
            if ($valor < 1 || $valor > self::MAX_HORAS) {
                throw ValidationException::withMessages([$campo => 'Indica un número entero de horas, de 1 a '.self::MAX_HORAS.'.']);
            }

            return $valor;
        };
        [$respuesta, $resolucion] = [$horas('horas_respuesta'), $horas('horas_resolucion')];
        if ($resolucion < $respuesta) {
            throw ValidationException::withMessages(['horas_resolucion' => 'La resolución no puede tener menos horas que la respuesta.']);
        }
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Explica el origen o el cambio de los plazos (de 10 a 1000 caracteres).']);
        }

        try {
            return DB::transaction(function () use ($actor, $token, $prioridad, $respuesta, $resolucion, $motivo) {
                $previa = PoliticaSla::query()->where('token_envio', $token)->first();
                if ($previa !== null) {
                    return (int) $previa->registrada_por_id === $actor->id ? $previa
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página.']);
                }
                $politica = (new PoliticaSla)->forceFill(['prioridad' => $prioridad, 'horas_respuesta' => $respuesta, 'horas_resolucion' => $resolucion,
                    'vigente_desde' => now(), 'motivo' => $motivo, 'registrada_por_id' => $actor->id, 'token_envio' => $token]);
                $politica->save();
                $this->auditoria->registrarSla('sla.politica_registrada', $politica, $actor, ['prioridad', 'horas_respuesta', 'horas_resolucion', 'vigente_desde', 'motivo'], [
                    'prioridad' => ['antes' => null, 'despues' => $prioridad->value], 'horas_respuesta' => ['antes' => null, 'despues' => $respuesta],
                    'horas_resolucion' => ['antes' => null, 'despues' => $resolucion],
                ]);

                return $politica;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página.']);
        }
    }
}
