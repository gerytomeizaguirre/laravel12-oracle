<?php

namespace App\Http\Controllers\Medicion;

use App\Actions\Medicion\CorregirLectura;
use App\Actions\Medicion\RevisarLectura;
use App\Enums\EstadoLectura;
use App\Http\Controllers\Controller;
use App\Http\Requests\Medicion\CorregirLecturaSolicitud;
use App\Http\Requests\Medicion\RevisarLecturaSolicitud;
use App\Models\Activo;
use App\Models\LecturaMedidor;
use App\Models\Proceso;
use App\Queries\Medicion\FacultadesMedicion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Fase 4 (D-03 §2.4): ficha, revisión independiente y corrección auditable de lecturas. */
class LecturaController extends Controller
{
    /** Cola de revisión: lecturas pendientes de los procesos que el Supervisor tiene a cargo (no las propias). */
    public function revision(Request $request, FacultadesMedicion $facultades): View
    {
        Gate::authorize('revisarAlguna', LecturaMedidor::class);
        $actor = $request->user();
        $procesos = Proceso::query()->visiblePara($actor)->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0])->get()
            ->filter(fn (Proceso $p) => $facultades->supervisorDelProceso($actor, $p))->pluck('id');
        $lecturas = LecturaMedidor::query()->where('estado', EstadoLectura::EnRevision->value)
            ->whereIn('activo_id', Activo::query()->whereIn('proceso_id', $procesos->all() ?: [0])->select('id'))
            ->with(['medidor.variable', 'activoMedido:id,codigo,nombre', 'registradoPor:id,name'])
            ->orderBy('registrado_at')->paginate(20);

        return view('medicion.revision', ['lecturas' => $lecturas]);
    }

    public function show(Request $request, LecturaMedidor $lectura): View
    {
        Gate::authorize('view', $lectura);
        $lectura->load(['medidor.variable', 'activoMedido:id,codigo,nombre', 'registradoPor:id,name', 'revisadaPor:id,name', 'corrige', 'correccion']);

        return view('medicion.lectura', ['lectura' => $lectura]);
    }

    public function revisar(RevisarLecturaSolicitud $request, LecturaMedidor $lectura, RevisarLectura $revisar): RedirectResponse
    {
        $lectura = $revisar->ejecutar($request->user(), $lectura, $request->validated('decision'), $request->validated('motivo'));

        return redirect()->route('lecturas.show', $lectura)->with('status', match ($lectura->estado) {
            EstadoLectura::Valida => 'Lectura validada: ya produce sus efectos.',
            EstadoLectura::Devuelta => 'Lectura devuelta para corrección: se conserva sin efectos y se avisó a su autor.',
            default => 'Lectura rechazada: se conserva sin efectos.',
        });
    }

    public function corregir(CorregirLecturaSolicitud $request, LecturaMedidor $lectura, CorregirLectura $corregir): RedirectResponse
    {
        $nueva = $corregir->ejecutar($request->user(), $lectura, $request->validated());

        return redirect()->route('lecturas.show', $nueva)->with('status', 'Corrección registrada como lectura nueva; la original se conserva como «corregida».');
    }
}
