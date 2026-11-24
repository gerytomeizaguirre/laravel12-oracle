<?php

namespace App\Http\Controllers\Catalogo;

use App\Actions\Catalogo\GestionarAplicacion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalogo\GuardarAplicacionSolicitud;
use App\Models\AplicacionCatalogo;
use App\Models\CatalogoActividad;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Reglas de aplicabilidad de una plantilla (solo Administrador). Redirige siempre a la ficha. */
class AplicacionCatalogoController extends Controller
{
    public function store(GuardarAplicacionSolicitud $request, CatalogoActividad $plantilla, GestionarAplicacion $gestionar): RedirectResponse
    {
        $gestionar->agregar($request->user(), $plantilla, $request->validated());

        return $this->volver($plantilla, 'Regla de aplicabilidad guardada.');
    }

    public function retirar(Request $request, CatalogoActividad $plantilla, AplicacionCatalogo $aplicacion, GestionarAplicacion $gestionar): RedirectResponse
    {
        Gate::authorize('update', $plantilla);
        $gestionar->cambiarEstado($request->user(), $plantilla, $aplicacion, false);

        return $this->volver($plantilla, 'Regla retirada. Se conserva su registro; ya no alcanza nuevos contextos.');
    }

    public function reactivar(Request $request, CatalogoActividad $plantilla, AplicacionCatalogo $aplicacion, GestionarAplicacion $gestionar): RedirectResponse
    {
        Gate::authorize('update', $plantilla);
        $gestionar->cambiarEstado($request->user(), $plantilla, $aplicacion, true);

        return $this->volver($plantilla, 'Regla reactivada.');
    }

    private function volver(CatalogoActividad $plantilla, string $mensaje): RedirectResponse
    {
        return redirect()->to(route('catalogo.show', $plantilla).'#aplicabilidad')->with('status', $mensaje);
    }
}
