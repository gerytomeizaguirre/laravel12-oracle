<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionGarantias;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\DocumentoGarantiaSolicitud;
use App\Http\Requests\Proyectos\GuardarGarantiaSolicitud;
use App\Models\Contrato;
use App\Models\DocumentoGarantia;
use App\Models\GarantiaContrato;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** M8.4 (RF-070): garantías de un contrato. Rutas anidadas con scopeBindings: una garantía de otro contrato da 404. */
class GarantiaController extends Controller
{
    public function create(Contrato $contrato): View
    {
        Gate::authorize('create', [GarantiaContrato::class, $contrato]);
        $contrato->load('proyecto');

        return view('contratos.garantias.formulario', ['contrato' => $contrato, 'garantia' => null, 'tokenEnvio' => (string) Str::uuid()]);
    }

    public function store(GuardarGarantiaSolicitud $request, Contrato $contrato, GestionGarantias $gestion): RedirectResponse
    {
        $garantia = $gestion->crear($request->user(), $contrato, $request->validated());

        return redirect()->route('contratos.garantias.show', [$contrato, $garantia])->with('status', $garantia->wasRecentlyCreated
            ? "Garantía {$garantia->codigo} registrada. Adjunta su documento privado." : 'Este formulario ya había registrado la garantía; no se duplicó.');
    }

    public function show(Contrato $contrato, GarantiaContrato $garantia): View
    {
        Gate::authorize('view', $garantia);
        $contrato->load(['proyecto', 'proveedores']);
        $garantia->load(['creadaPor:id,name', 'versiones' => fn ($q) => $q->orderByDesc('version')->with('registradaPor:id,name'),
            'documentos' => fn ($q) => $q->orderByDesc('id')->with('registradoPor:id,name')]);

        return view('contratos.garantias.show', ['contrato' => $contrato, 'garantia' => $garantia, 'tokenEnvio' => (string) Str::uuid()]);
    }

    public function edit(Contrato $contrato, GarantiaContrato $garantia): View
    {
        Gate::authorize('update', $garantia);
        $contrato->load('proyecto');

        return view('contratos.garantias.formulario', compact('contrato', 'garantia'));
    }

    public function update(GuardarGarantiaSolicitud $request, Contrato $contrato, GarantiaContrato $garantia, GestionGarantias $gestion): RedirectResponse
    {
        $cambio = $gestion->actualizar($request->user(), $garantia, $request->validated());

        return redirect()->route('contratos.garantias.show', [$contrato, $garantia])->with('status', $cambio
            ? "Garantía {$garantia->codigo} actualizada: versión ".$garantia->fresh()->version.' con su motivo.' : 'No había cambios: no se publicó una versión nueva.');
    }

    public function documento(DocumentoGarantiaSolicitud $request, Contrato $contrato, GarantiaContrato $garantia, GestionGarantias $gestion): RedirectResponse
    {
        [$documento, $nuevo] = $gestion->documentar($request->user(), $garantia, $request->validated(), $request->file('archivo'));

        return redirect()->route('contratos.garantias.show', [$contrato, $garantia])->with('status', $nuevo
            ? "Documento «{$documento->nombre_original}» incorporado de forma privada." : 'Este documento ya se había incorporado; no se duplicó.');
    }

    public function descargar(Contrato $contrato, GarantiaContrato $garantia, DocumentoGarantia $documento): StreamedResponse
    {
        Gate::authorize('descargar', $garantia);
        abort_unless((int) $documento->garantia_id === (int) $garantia->id, 404);

        return ArchivosPrivados::descargar($documento->ruta, $documento->nombre_original, $documento->mime);
    }
}
