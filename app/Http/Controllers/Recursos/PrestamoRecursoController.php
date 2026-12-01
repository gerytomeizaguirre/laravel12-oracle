<?php

namespace App\Http\Controllers\Recursos;

use App\Actions\Recursos\CrearReserva;
use App\Actions\Recursos\SolicitarPrestamoRecurso;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recursos\GuardarPrestamoSolicitud;
use App\Models\Operacion;
use App\Models\SolicitudPrestamoRecurso;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PrestamoRecursoController extends Controller
{
    public function index(Request $request): View
    {
        $actor = $request->user();
        if ($actor->rolDefinido() !== Rol::Supervisor || ! $actor->activo) {
            throw new AuthorizationException;
        }

        return view('recursos.prestamos', [
            'operaciones' => Operacion::query()->visiblePara($actor)->conProcesoAlAlcance($actor)
                ->whereIn('estado', array_map(fn ($estado) => $estado->value, CrearReserva::ESTADOS_OPERACION))
                ->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0])
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id']),
            'solicitudes' => SolicitudPrestamoRecurso::query()->where('solicitante_id', $actor->id)
                ->with(['operacion:id,codigo', 'recurso:id,codigo'])
                ->latest('id')->paginate(20),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(GuardarPrestamoSolicitud $request, SolicitarPrestamoRecurso $solicitar): RedirectResponse
    {
        try {
            $solicitar->ejecutar($request->user(), $request->datos());
        } catch (ValidationException $error) {
            // Los rechazos de la acción se muestran junto al formulario, en la misma bolsa que la validación.
            throw $error->errorBag('prestamo');
        }

        return redirect()->route('prestamos.index')->with('status', 'Solicitud registrada como pendiente. No reserva capacidad ni autoriza la entrega.');
    }
}
