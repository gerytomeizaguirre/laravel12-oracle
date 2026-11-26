<?php

namespace App\Http\Controllers\Recursos;

use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recursos\CancelarReservaSolicitud;
use App\Http\Requests\Recursos\GuardarReservaSolicitud;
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

    public function activar(Request $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        Gate::authorize('gestiona', $recurso);
        $cambiar->activar($request->user(), $reserva);

        return $this->volver($recurso, "Reserva {$reserva->codigo}: recurso entregado (en uso).");
    }

    public function liberar(Request $request, Recurso $recurso, Reserva $reserva, CambiarEstadoReserva $cambiar): RedirectResponse
    {
        Gate::authorize('gestiona', $recurso);
        $cambiar->liberar($request->user(), $reserva);

        return $this->volver($recurso, "Reserva {$reserva->codigo}: recurso liberado.");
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
