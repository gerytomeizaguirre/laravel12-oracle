<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\DecidirPresentacion;
use App\Actions\Proyectos\PresentarEntregable;
use App\Enums\EstadoRecepcionEntregable;
use App\Enums\TipoEjecucion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\DecidirPresentacionSolicitud;
use App\Http\Requests\Proyectos\PresentarEntregableSolicitud;
use App\Models\EntregableProyecto;
use App\Models\EvidenciaEntregable;
use App\Models\HistorialCronograma;
use App\Models\PresentacionEntregable;
use App\Models\Proyecto;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** M8.4: ficha de recepción del entregable, presentación, verificación y descarga autorizada de evidencias. */
class RecepcionEntregableController extends Controller
{
    public function show(Request $request, Proyecto $proyecto, EntregableProyecto $entregable, ConformidadEntregablesProyecto $conformidad): View
    {
        Gate::authorize('view', $entregable);
        $entregable->load(['hito', 'proyecto.operacion', 'actividad.responsable',
            'asignaciones' => fn ($q) => $q->orderByDesc('activa')->orderBy('id')->with(['usuario', 'proveedor', 'contrato']),
            'presentaciones' => fn ($q) => $q->orderByDesc('numero')->with(['registrador', 'ejecutor', 'proveedor', 'contrato', 'evidencias', 'decision.verificador'])]);
        $estado = $conformidad->estado($entregable);
        $usuario = $request->user();

        return view('proyectos.entregables.recepcion', [
            'proyecto' => $proyecto, 'entregable' => $entregable, 'estado' => $estado,
            'puedePresentar' => in_array($estado, [EstadoRecepcionEntregable::Pendiente, EstadoRecepcionEntregable::Devuelto], true)
                && $usuario->can('presentar', $entregable),
            'puedeVerificar' => $estado === EstadoRecepcionEntregable::Presentado && $usuario->can('verificar', $entregable),
            'asignacionesExternas' => $entregable->tipo_ejecucion === TipoEjecucion::Externa
                ? $entregable->asignaciones->where('activa', true)->values() : collect(),
            'historial' => HistorialCronograma::query()->where('entidad', 'entregable')->where('entidad_id', $entregable->id)
                ->with('registradaPor:id,name')->orderByDesc('id')->get(),
            'tokenEnvio' => (string) Str::uuid(),
        ]);
    }

    public function presentar(PresentarEntregableSolicitud $request, Proyecto $proyecto, EntregableProyecto $entregable, PresentarEntregable $accion): RedirectResponse
    {
        $presentacion = $accion->ejecutar($request->user(), $entregable, $request->validated());

        return redirect()->route('proyectos.entregables.show', [$proyecto, $entregable])->with('status', $presentacion->wasRecentlyCreated
            ? "Presentación n.º {$presentacion->numero} registrada. Queda pendiente de verificación independiente."
            : 'Este formulario ya había registrado la presentación; no se duplicó.');
    }

    public function decidir(DecidirPresentacionSolicitud $request, Proyecto $proyecto, EntregableProyecto $entregable,
        PresentacionEntregable $presentacion, DecidirPresentacion $accion): RedirectResponse
    {
        $decision = $accion->ejecutar($request->user(), $entregable, $presentacion, $request->validated());

        return redirect()->route('proyectos.entregables.show', [$proyecto, $entregable])->with('status',
            "Presentación n.º {$presentacion->numero}: {$decision->decision->etiqueta()}. La recepción técnica global de la orden sigue en M5.");
    }

    public function descargar(Proyecto $proyecto, EntregableProyecto $entregable, PresentacionEntregable $presentacion, EvidenciaEntregable $evidencia): StreamedResponse
    {
        Gate::authorize('descargar', $entregable);
        abort_unless((int) $evidencia->presentacion_id === (int) $presentacion->id, 404);

        return ArchivosPrivados::descargar($evidencia->ruta, $evidencia->nombre_original, $evidencia->mime);
    }
}
