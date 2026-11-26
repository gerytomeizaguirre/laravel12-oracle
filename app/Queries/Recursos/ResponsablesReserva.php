<?php

namespace App\Queries\Recursos;

use App\Enums\EstadoActividad;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\MovimientoReserva;
use App\Models\Reserva;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * M9.3: quién puede recibir una entrega o devolver unidades, según las relaciones M5 existentes (regla
 * provisional restrictiva hasta que exista una política institucional de custodia):
 *
 * - Reserva con actividad: el responsable de esa actividad (si no está terminada) o el supervisor de la orden.
 * - Reserva sin actividad: el supervisor de la orden o el responsable de una actividad no terminada de la orden.
 * - Siempre con cuenta activa, rol distinto de Auditor y proceso de la orden a su alcance.
 *
 * Para devolver se admite además a quien recibió la entrega, aunque después haya perdido la asignación o su
 * cuenta esté desactivada: la devolución física debe poder documentarse.
 */
class ResponsablesReserva
{
    /** @return Collection<int, User> ordenados por nombre */
    public function receptores(Reserva $reserva): Collection
    {
        $operacion = $reserva->operacion;
        $ids = collect([$operacion->supervisor_id]);
        $actividades = Actividad::query()->where('operacion_id', $operacion->id)
            ->whereIn('estado', EstadoActividad::valoresNoTerminales())
            ->when($reserva->actividad_id, fn ($q, $id) => $q->whereKey($id));
        $ids = $ids->merge($actividades->pluck('responsable_id'))->filter()->unique();

        return User::query()->whereKey($ids->all())->orderBy('name')->get()
            ->filter(fn (User $u) => $u->puedeAcceder() && $u->rolDefinido() !== null && $u->rolDefinido() !== Rol::Auditor
                && $operacion->procesoAlAlcance($u))
            ->values();
    }

    /** @return Collection<int, User> */
    public function quienesDevuelven(Reserva $reserva): Collection
    {
        $receptor = MovimientoReserva::query()->where('reserva_id', $reserva->id)->whereNotNull('reserva_entregada_id')->value('responsable_id');
        $lista = $this->receptores($reserva);
        if ($receptor !== null && ! $lista->contains('id', (int) $receptor) && ($usuario = User::query()->find($receptor))) {
            $lista->prepend($usuario);
        }

        return $lista->values();
    }
}
