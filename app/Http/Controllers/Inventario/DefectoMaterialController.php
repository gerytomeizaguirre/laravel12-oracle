<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionDefectosMaterial;
use App\Http\Controllers\Controller;
use App\Models\LoteMaterial;
use App\Models\ReporteDefectoMaterial;
use App\Models\TareaTrabajo;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reporte de material defectuoso (desde la tarea) y decisión del Supervisor (desde el material). */
class DefectoMaterialController extends Controller
{
    public function __construct(private GestionDefectosMaterial $gestion) {}

    public function store(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('defecto', [
            'lote_material_id' => ['required', 'integer', 'min:1'], 'descripcion' => ['required', 'string', 'min:10', 'max:1000'],
            'evidencia' => ['nullable', ...ArchivosPrivados::reglas()],
        ], ArchivosPrivados::mensajes('evidencia'));
        try {
            $reporte = $this->gestion->reportar($request->user(), $tarea, LoteMaterial::query()->findOrFail($v['lote_material_id']),
                $v['descripcion'], $request->file('evidencia'));
        } catch (ValidationException $e) {
            throw $e->errorBag('defecto');
        }

        return back()->with('status', 'Defecto '.$reporte->codigo.' reportado: el lote quedó bloqueado hasta que el Supervisor decida.');
    }

    public function decidir(Request $request, ReporteDefectoMaterial $reporte): RedirectResponse
    {
        $v = $request->validateWithBag('decision'.$reporte->id, ['decision' => ['required', Rule::in(['liberar', 'confirmar'])],
            'motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $actual = $this->gestion->decidir($request->user(), $reporte, $v['decision'] === 'confirmar', $v['motivo']);

        return back()->with('status', $actual->estado === ReporteDefectoMaterial::CONFIRMADO ? 'Defecto confirmado: el lote queda fuera del inventario disponible.' : 'Lote liberado.');
    }

    public function evidencia(Request $request, ReporteDefectoMaterial $reporte): StreamedResponse
    {
        Gate::authorize('view', $reporte->lote->material);
        abort_if($reporte->evidencia_ruta === null, 404);

        return Storage::disk('privado')->download($reporte->evidencia_ruta, $reporte->evidencia_nombre);
    }
}
