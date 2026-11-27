<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\CrearPresupuesto;
use App\Actions\Presupuestos\CrearVersionPresupuesto;
use App\Actions\Presupuestos\EditarBorrador;
use App\Actions\Presupuestos\EliminarPartida;
use App\Actions\Presupuestos\GuardarPartida;
use App\Actions\Presupuestos\PresentarPresupuesto;
use App\Http\Controllers\Controller;
use App\Http\Requests\Presupuestos\BorradorSolicitud;
use App\Http\Requests\Presupuestos\CrearPresupuestoSolicitud;
use App\Http\Requests\Presupuestos\PartidaSolicitud;
use App\Models\Operacion;
use App\Queries\Presupuestos\PanelPresupuesto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** M10.1 (UX-45): presupuesto de la orden. Las acciones reautorizan y revalidan todo con la orden bloqueada. */
class PresupuestoController extends Controller
{
    public function show(Request $request, Operacion $operacion, PanelPresupuesto $panel): View
    {
        Gate::authorize('verPresupuesto', $operacion);

        return view('presupuestos.show', $panel->datos($request->user(), $operacion, $request->integer('version') ?: null, $request->integer('editar') ?: null)
            + ['token' => (string) Str::uuid()]);
    }

    public function store(CrearPresupuestoSolicitud $request, Operacion $operacion, CrearPresupuesto $crear): RedirectResponse
    {
        $crear->ejecutar($request->user(), $operacion, [
            'moneda_id' => (int) $request->validated('moneda_id'),
            'justificacion' => ($j = trim((string) $request->validated('justificacion'))) === '' ? null : $j,
            'token_envio' => $request->validated('token_envio'),
        ]);

        return $this->volver($operacion, 'Presupuesto creado en borrador (versión 1). Añade sus partidas y preséntalo para autorización.');
    }

    public function update(BorradorSolicitud $request, Operacion $operacion, int $version, EditarBorrador $editar): RedirectResponse
    {
        $editar->ejecutar($request->user(), $operacion, $version, $request->validated('justificacion'));

        return $this->volver($operacion, 'Justificación del borrador guardada.');
    }

    public function partidaStore(PartidaSolicitud $request, Operacion $operacion, int $version, GuardarPartida $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $operacion, $version, $request->validated());

        return $this->volver($operacion, 'Partida añadida. El importe y el total se calcularon en el servidor.', '#partidas');
    }

    public function partidaUpdate(PartidaSolicitud $request, Operacion $operacion, int $version, int $partida, GuardarPartida $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $operacion, $version, $request->validated(), $partida);

        return $this->volver($operacion, 'Partida actualizada.', '#partidas');
    }

    public function partidaDestroy(Request $request, Operacion $operacion, int $version, int $partida, EliminarPartida $eliminar): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $eliminar->ejecutar($request->user(), $operacion, $version, $partida);

        return $this->volver($operacion, 'Partida eliminada del borrador.', '#partidas');
    }

    public function presentar(BorradorSolicitud $request, Operacion $operacion, int $version, PresentarPresupuesto $presentar): RedirectResponse
    {
        $solicitud = $presentar->ejecutar($request->user(), $operacion, $version, $request->validated('observaciones'));

        return $this->volver($operacion, "Presupuesto presentado: solicitud presupuestaria n.º {$solicitud->numero} pendiente de un aprobador designado.");
    }

    public function versionStore(BorradorSolicitud $request, Operacion $operacion, CrearVersionPresupuesto $crear): RedirectResponse
    {
        $version = $crear->ejecutar($request->user(), $operacion, (string) ($request->validated('token_envio') ?? Str::uuid()));

        return $this->volver($operacion, "Versión {$version->numero} creada en borrador a partir de la versión anterior, que se conserva sin cambios.");
    }

    private function volver(Operacion $operacion, string $mensaje, string $ancla = ''): RedirectResponse
    {
        return redirect()->to(route('operaciones.presupuesto.show', $operacion).$ancla)->with('status', $mensaje);
    }
}
