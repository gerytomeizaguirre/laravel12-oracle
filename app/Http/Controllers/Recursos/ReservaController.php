<?php

namespace App\Http\Controllers\Recursos;

use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recursos\CancelarReservaSolicitud;
use App\Http\Requests\Recursos\DevolverReservaSolicitud;
use App\Http\Requests\Recursos\EntregarReservaSolicitud;
use App\Http\Requests\Recursos\GuardarReservaSolicitud;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Reservas de un recurso. Las rutas usan enlaces con alcance: una reserva de otro recurso responde
 * 404 aunque se conozca su ID. Cada acción vuelve a autorizar y validar con las filas bloqueadas.
 */
class ReservaController extends Controller
{
    public function store(GuardarReservaSolicitud $request, Recurso $recurso, CrearReserva $crear): RedirectResponse
    {
        try {
            $reserva = $crear->ejecutar($request->user(), $recurso->id, $request->datos());
        } catch (ValidationException $error) {
            // Los conflictos se muestran junto al formulario de reserva.
            throw $error->errorBag('reserva');
        }

        // M9.2: un reenvío idéntico (doble clic, retransmisión) devuelve la reserva ya creada sin crear otra.
        return $this->volver($recurso, $reserva->wasRecentlyCreated
            ? "Reserva {$reserva->codigo} registrada para {$reserva->periodoLocal()}."
            : "La reserva {$reserva->codigo} ya estaba registrada con estos datos: no se creó otra.");
    }

    /** M9.3: entrega con receptor autorizado y hora del servidor; un reenvío idéntico no duplica el movimiento. */
    public function activar(EntregarReservaSolicitud $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        $movimiento = $cambiar->activar($request->user(), $reserva, $request->datos());
        $receptor = $movimiento->responsable()->value('name');

        return $this->volver($recurso, $movimiento->wasRecentlyCreated
            ? "Reserva {$reserva->codigo}: recurso entregado a {$receptor} ({$movimiento->codigo}, {$movimiento->ocurrido_at->timezone(Operacion::ZONA)->format('d/m/Y H:i')})."
            : "El movimiento ya se había registrado ({$movimiento->codigo}): no se repitió la entrega.");
    }

    /** M9.3: devolución total o parcial; la reserva se libera solo cuando no queda nada pendiente. */
    public function devolver(DevolverReservaSolicitud $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        $movimiento = $cambiar->devolver($request->user(), $reserva, $request->datos());
        if (! $movimiento->wasRecentlyCreated) {
            return $this->volver($recurso, "El movimiento ya se había registrado ({$movimiento->codigo}): no se repitió la devolución.");
        }

        return $this->volver($recurso, $movimiento->pendiente_despues === 0
            ? "Reserva {$reserva->codigo}: devolución completa registrada ({$movimiento->codigo}). La reserva queda liberada."
            : "Reserva {$reserva->codigo}: devolución parcial de {$recurso->formatearCantidad($movimiento->cantidad)} registrada ({$movimiento->codigo}). "
                .($movimiento->pendiente_despues === 1 ? 'Queda ' : 'Quedan ').$recurso->formatearCantidad($movimiento->pendiente_despues)
                .($movimiento->pendiente_despues === 1 ? ' pendiente.' : ' pendientes.'));
    }

    /** Devolución total de lo pendiente (flujo heredado). */
    public function liberar(Request $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        Gate::authorize('gestiona', $recurso);
        $movimiento = $cambiar->liberar($request->user(), $reserva);

        return $this->volver($recurso, "Reserva {$reserva->codigo}: recurso devuelto y liberado ({$movimiento->codigo}).");
    }

    public function cancelar(CancelarReservaSolicitud $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        $cambiar->cancelar($request->user(), $reserva, $request->motivo());

        return $this->volver($recurso, "Reserva {$reserva->codigo} cancelada.");
    }

    private function volver(Recurso $recurso, string $mensaje): RedirectResponse
    {
        return redirect()->to(route('recursos.show', $recurso).'#reservas')->with('status', $mensaje);
    }
}
