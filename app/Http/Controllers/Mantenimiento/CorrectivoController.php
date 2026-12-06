<?php

namespace App\Http\Controllers\Mantenimiento;

use App\Actions\Mantenimiento\RegistrarMantenimientoCorrectivo;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimiento\GuardarCorrectivoSolicitud;
use App\Models\Operacion;
use App\Queries\Mantenimiento\OpcionesCorrectivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * M6.4: registro de necesidades de mantenimiento correctivo. Crea una orden M5 en borrador; la consulta, el ciclo de
 * vida, la intervención y la recepción usan las pantallas existentes de órdenes (no hay un segundo sistema).
 */
class CorrectivoController extends Controller
{
    public function create(Request $request, OpcionesCorrectivo $opciones): View
    {
        Gate::authorize('create', Operacion::class);
        $actor = $request->user();
        $opcionesFormulario = $opciones->para($actor);
        $valores = ['prioridad' => Prioridad::Alta->value, 'supervisor_id' => $actor->rolDefinido() === Rol::Supervisor ? $actor->id : null,
            'fecha_reporte' => now(Operacion::ZONA)->format('Y-m-d\TH:i'), 'fecha_inicio' => Operacion::hoy(), 'fecha_limite' => Operacion::hoy()];

        $origen = null;

        return view('mantenimiento.correctivos.crear', [
            ...$opcionesFormulario,
            'valores' => $valores,
            'prioridades' => Prioridad::cases(),
            'origen' => $origen,
            'tokenEnvio' => (string) Str::uuid(),
        ]);
    }

    public function store(GuardarCorrectivoSolicitud $request, RegistrarMantenimientoCorrectivo $registrar): RedirectResponse
    {
        $operacion = $registrar->ejecutar($request->user(), $request->datos(), $request->token());
        if (! $operacion->wasRecentlyCreated) {
            return redirect()->route('operaciones.show', $operacion)
                ->with('status', "La orden correctiva {$operacion->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
        }

        return redirect()->route('operaciones.show', $operacion)->with('status',
            "Orden correctiva {$operacion->codigo} registrada en borrador. Planifícala y solicita la autorización técnica antes de ejecutarla.");
    }
}
