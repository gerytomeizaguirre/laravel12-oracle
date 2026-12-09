<?php

namespace App\Actions\Campo;

use App\Enums\Rol;
use App\Models\HoraExtra;
use App\Models\RegistroTiempo;
use App\Models\User;
use App\Support\Contabilidad\Jornada;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plan v4 (C-8): horas extra. Las horas de una persona en un día son la suma de sus tramos (cronómetro y horas
 * declaradas); lo que pasa de la jornada diaria es extra hasta el máximo diario; lo que excede el máximo queda
 * registrado pero no se paga como extra. Quedan «Por autorizar»: las de un operador las decide el Supervisor de una
 * infraestructura donde trabaja; las de un Supervisor, el Administrador. Nadie decide las propias.
 */
class GestionHorasExtra
{
    /** Recalcula el día de la persona tras abrir, cerrar, declarar o anular un tramo. */
    public function recalcular(int $userId, string $fecha): ?HoraExtra
    {
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $fecha, Zona::ZONA)->utc();
        $tramos = RegistroTiempo::query()->vigentes()->whereNotNull('fin')->where('user_id', $userId)
            ->where('inicio', '>=', $inicio)->where('inicio', '<', $inicio->addDay())->get();
        $horas = round($tramos->sum(fn (RegistroTiempo $r) => $r->minutos()) / 60, 2);
        $extra = round(max(0, min($horas - Jornada::horasDiarias(), Jornada::maximoExtraDiario())), 2);
        $excedidas = round(max(0, $horas - Jornada::horasDiarias() - Jornada::maximoExtraDiario()), 2);
        $fila = HoraExtra::query()->where('user_id', $userId)->whereDate('fecha', $fecha)->lockForUpdate()->first();
        if ($extra <= 0) {
            $fila?->delete();

            return null;
        }
        $fila ??= (new HoraExtra)->forceFill(['user_id' => $userId, 'fecha' => $fecha, 'estado' => HoraExtra::POR_AUTORIZAR]);
        $cambia = $fila->exists && ((float) $fila->horas_extra !== $extra || (float) $fila->horas_trabajadas !== $horas);
        $fila->forceFill(['horas_trabajadas' => $horas, 'horas_extra' => $extra, 'horas_excedidas' => $excedidas]
            + ($cambia ? ['estado' => HoraExtra::POR_AUTORIZAR, 'decidido_por_id' => null, 'decidido_at' => null, 'motivo' => null] : []))->save();

        return $fila;
    }

    public function puedeDecidir(User $actor, HoraExtra $horas): bool
    {
        if (! $actor->puedeAcceder() || (int) $horas->user_id === $actor->id) {
            return false;
        }
        // Siempre la cuenta completa: una relación cargada con columnas parciales (sin «activo») negaría la decisión.
        $persona = User::query()->find($horas->user_id);
        if ($persona === null) {
            return false;
        }
        $alcance = app(AlcanceInfraestructura::class);

        return match ($persona->rolDefinido()) {
            Rol::Operador => $actor->rolDefinido() === Rol::Supervisor && array_intersect($alcance->gestionadas($actor), $alcance->deTrabajo($persona)) !== [],
            Rol::Supervisor => $actor->rolDefinido() === Rol::Administrador,
            default => false,
        };
    }

    /** Horas extra que la cuenta puede consultar: las suyas y las que le toca decidir (el Administrador, todas). */
    public static function visibles(User $actor): Builder
    {
        $consulta = HoraExtra::query()->with(['usuario:id,name,rol,tarifa_hora,activo', 'decididoPor:id,name']);
        if ($actor->rolDefinido() === Rol::Administrador) {
            return $consulta;
        }
        if ($actor->rolDefinido() === Rol::Supervisor) {
            $alcance = app(AlcanceInfraestructura::class);
            $mias = $alcance->gestionadas($actor);
            $ids = User::query()->where('rol', Rol::Operador->value)->get()->filter(fn (User $u) => array_intersect($mias, $alcance->deTrabajo($u)) !== [])
                ->pluck('id')->push($actor->id)->all();

            return $consulta->whereIn('user_id', $ids);
        }

        return $consulta->where('user_id', $actor->id);
    }

    public function decidir(User $actor, HoraExtra $horas, bool $aprobar, ?string $motivo): HoraExtra
    {
        return DB::transaction(function () use ($actor, $horas, $aprobar, $motivo) {
            $actual = HoraExtra::query()->with('usuario')->lockForUpdate()->findOrFail($horas->id);
            if ($actual->estado !== HoraExtra::POR_AUTORIZAR) {
                throw ValidationException::withMessages(['horas' => 'Estas horas extra ya fueron decididas.']);
            }
            if (! $this->puedeDecidir($actor, $actual)) {
                throw new AuthorizationException('No te corresponde autorizar estas horas extra.');
            }
            $motivo = is_string($motivo) && trim($motivo) !== '' ? mb_substr(trim($motivo), 0, 500) : null;
            if (! $aprobar && $motivo === null) {
                throw ValidationException::withMessages(['motivo' => 'Indica por qué se rechazan las horas extra.']);
            }
            $actual->forceFill(['estado' => $aprobar ? HoraExtra::APROBADA : HoraExtra::RECHAZADA, 'decidido_por_id' => $actor->id,
                'decidido_at' => now(), 'motivo' => $motivo])->save();

            return $actual;
        });
    }
}
