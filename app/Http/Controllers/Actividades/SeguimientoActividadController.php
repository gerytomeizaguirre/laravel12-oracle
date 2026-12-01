<?php

namespace App\Http\Controllers\Actividades;

use App\Actions\Actividades\RegistrarSeguimientoActividad;
use App\Http\Controllers\Controller;
use App\Http\Requests\Actividades\GuardarEvidenciaSolicitud;
use App\Http\Requests\Actividades\GuardarNotaSolicitud;
use App\Models\Actividad;
use App\Models\Evidencia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Notas y evidencias privadas de una actividad. */
class SeguimientoActividadController extends Controller
{
    public function nota(GuardarNotaSolicitud $request, Actividad $actividad, RegistrarSeguimientoActividad $seguimiento): RedirectResponse
    {
        $seguimiento->nota($request->user(), $actividad, $request->contenido());

        return redirect()->to(route('actividades.show', $actividad).'#notas')->with('status', 'Nota registrada.');
    }

    public function evidencia(GuardarEvidenciaSolicitud $request, Actividad $actividad, RegistrarSeguimientoActividad $seguimiento): RedirectResponse
    {
        try {
            $evidencia = $seguimiento->evidencia($request->user(), $actividad, $request->archivo(), $request->datosVersion());
        } catch (ValidationException $error) {
            throw $error->errorBag('evidencia');
        }

        return redirect()->to(route('actividades.show', $actividad).'#evidencias')
            ->with('status', "Evidencia «{$evidencia->nombre_original}» adjuntada.");
    }

    /** Descarga autorizada: quien puede ver la actividad; nunca un enlace público al archivo. */
    public function descargar(Actividad $actividad, Evidencia $evidencia): StreamedResponse
    {
        Gate::authorize('view', $actividad);
        $disco = Storage::disk(Evidencia::DISCO);
        abort_unless($disco->exists($evidencia->ruta), 404);

        return $disco->download($evidencia->ruta, $evidencia->nombre_original, [
            'Content-Type' => $evidencia->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
