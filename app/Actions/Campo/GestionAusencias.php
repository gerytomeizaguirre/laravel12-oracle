<?php

namespace App\Actions\Campo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoAusencia;
use App\Models\Ausencia;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Equipos de campo, etapa 2: ausencias del personal (fechas civiles, ambos días incluidos, hasta 366 días). Las
 * registra un Supervisor de la persona, nunca la propia; no se solapan con otra vigente de la misma persona (fila de
 * usuario bloqueada). No se editan: se anulan con motivo. No cambian asignaciones: la carga de trabajo avisa los
 * trabajos que caen en una ausencia.
 */
class GestionAusencias
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  user_id, tipo, desde, hasta, nota, token_envio */
    public function registrar(User $actor, array $datos): Ausencia
    {
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $tipo = TipoAusencia::tryFrom((string) ($datos['tipo'] ?? ''))
            ?? throw ValidationException::withMessages(['tipo' => 'Elige el tipo de ausencia.']);
        $desde = $this->fecha($datos['desde'] ?? null, 'desde');
        $hasta = $this->fecha($datos['hasta'] ?? null, 'hasta');
        if ($hasta < $desde) {
            throw ValidationException::withMessages(['hasta' => 'La fecha final no puede ser anterior a la inicial.']);
        }
        if (now(Operacion::ZONA)->setDateFrom($desde)->diffInDays(now(Operacion::ZONA)->setDateFrom($hasta), true) > 365) {
            throw ValidationException::withMessages(['hasta' => 'Una ausencia abarca como máximo 366 días: registra otra para el resto.']);
        }
        $nota = is_string($datos['nota'] ?? null) && trim($datos['nota']) !== '' ? trim($datos['nota']) : null;
        if ($nota !== null && mb_strlen($nota) > 500) {
            throw ValidationException::withMessages(['nota' => 'La nota admite hasta 500 caracteres. No anotes diagnósticos ni datos médicos.']);
        }
        $id = is_string($datos['user_id'] ?? null) && ctype_digit($datos['user_id']) ? (int) $datos['user_id'] : (is_int($datos['user_id'] ?? null) ? $datos['user_id'] : null);

        try {
            return DB::transaction(function () use ($actor, $token, $tipo, $desde, $hasta, $nota, $id) {
                $previa = Ausencia::query()->where('token_envio', $token)->first();
                if ($previa !== null) {
                    return (int) $previa->registrada_por_id === $actor->id ? $previa
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página.']);
                }
                $persona = $id === null ? null : User::query()->lockForUpdate()->find($id);
                if ($persona === null || ! Gate::forUser($actor)->allows('registrarPara', [Ausencia::class, $persona])) {
                    throw ValidationException::withMessages(['user_id' => 'Elige una persona activa de tus áreas (tu propia ausencia la registra otro supervisor).']);
                }
                $solapada = Ausencia::query()->vigentes()->where('user_id', $persona->id)->entre($desde, $hasta)->orderBy('desde')->first();
                if ($solapada !== null) {
                    throw ValidationException::withMessages(['desde' => "{$persona->name} ya tiene una ausencia del {$solapada->desde->format('d/m/Y')} al {$solapada->hasta->format('d/m/Y')} que se cruza con estas fechas."]);
                }
                $ausencia = (new Ausencia)->forceFill(['user_id' => $persona->id, 'tipo' => $tipo, 'desde' => $desde, 'hasta' => $hasta, 'nota' => $nota,
                    'registrada_por_id' => $actor->id, 'token_envio' => $token]);
                $ausencia->save();
                $this->auditoria->registrarCampo('ausencia.registrada', $ausencia, $actor, array_values(array_filter(['user_id', 'tipo', 'desde', 'hasta', $nota ? 'nota' : null, 'estado'])), [
                    'user_id' => ['antes' => null, 'despues' => $persona->id], 'desde' => ['antes' => null, 'despues' => $desde],
                    'hasta' => ['antes' => null, 'despues' => $hasta], 'estado' => ['antes' => null, 'despues' => 'vigente'],
                ]);

                return $ausencia;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página.']);
        }
    }

    public function anular(User $actor, Ausencia $ausencia, ?string $motivo): Ausencia
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo_anulacion' => 'Explica por qué se anula la ausencia (de 10 a 1000 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $ausencia, $motivo) {
            $ausencia = Ausencia::query()->with('usuario')->lockForUpdate()->findOrFail($ausencia->id);
            Gate::forUser($actor)->authorize('anular', $ausencia);
            $ausencia->forceFill(['anulada_por_id' => $actor->id, 'anulada_at' => now(), 'motivo_anulacion' => $motivo])->save();
            $this->auditoria->registrarCampo('ausencia.anulada', $ausencia, $actor, ['estado', 'motivo'], ['estado' => ['antes' => 'vigente', 'despues' => 'anulada']]);

            return $ausencia;
        });
    }

    private function fecha(mixed $valor, string $campo): string
    {
        $fecha = is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) ? $valor : null;
        if ($fecha === null || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw ValidationException::withMessages([$campo => 'Indica una fecha válida.']);
        }

        return $fecha;
    }
}
