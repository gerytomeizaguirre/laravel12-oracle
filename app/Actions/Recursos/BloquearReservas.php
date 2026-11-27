<?php

namespace App\Actions\Recursos;

use App\Models\Activo;
use App\Models\Recurso;
use App\Models\Reserva;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Bloquea las reservas vigentes de una operación o actividad respetando el orden global de bloqueos
 * (operación → actividad → activo M3 → recurso → reservas): primero los activos y las filas de sus recursos, por id ascendente,
 * y después las reservas con lectura bloqueante, que en MySQL (REPEATABLE READ) lee la última versión
 * confirmada aunque la transacción ya tenga una instantánea anterior.
 *
 * Quien llama ya tiene bloqueada la operación (y la actividad); toda escritura de reservas bloquea la
 * operación primero, de modo que el conjunto no cambia mientras dura la transacción. La comprobación
 * final es defensiva: si aparecen reservas de recursos no bloqueados, se pide reintentar.
 */
class BloquearReservas
{
    /**
     * @param  Closure(): (HasMany<Reserva, *>|Builder<Reserva>)  $reservas  consulta nueva en cada llamada
     * @return Collection<int, Reserva> vigentes, con su recurso bloqueado cargado
     */
    public function vigentes(Closure $reservas): Collection
    {
        $ids = $reservas()->vigentes()->distinct()->pluck('recurso_id')->map(fn ($id) => (int) $id)->sort()->values();
        // M9.4: orden global operación → actividad → activo M3 → recurso → reserva (igual que CrearReserva y
        // CambiarEstadoReserva): primero los activos M3 que representan esos recursos, por id ascendente.
        $activos = $ids->isEmpty() ? collect()
            : Recurso::query()->whereKey($ids->all())->whereNotNull('activo_id')->pluck('activo_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($activos->isNotEmpty()) {
            Activo::query()->whereKey($activos->all())->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $recursos = $ids->isEmpty() ? collect()
            : Recurso::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $bloqueadas = $reservas()->vigentes()->orderBy('id')->lockForUpdate()->get();
        if ($bloqueadas->contains(fn (Reserva $r) => ! $recursos->has($r->recurso_id))
            || $recursos->contains(fn (Recurso $r) => $r->activo_id !== null && ! $activos->contains((int) $r->activo_id))) {
            throw ValidationException::withMessages([
                'estado' => 'Las reservas de recursos cambiaron mientras se procesaba la solicitud. Actualiza la página y vuelve a intentarlo.',
            ]);
        }

        return $bloqueadas->each(fn (Reserva $r) => $r->setRelation('recurso', $recursos[$r->recurso_id]));
    }
}
