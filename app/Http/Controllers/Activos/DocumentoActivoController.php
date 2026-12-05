<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\GestionDocumentosActivo;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\DocumentoActivo;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Documentos del activo: subir, retirar y descargar (privados; descarga autorizada y auditada). */
class DocumentoActivoController extends Controller
{
    public function store(Request $request, Activo $activo, GestionDocumentosActivo $documentos): RedirectResponse
    {
        Gate::authorize('gestionarDocumentos', $activo);
        try {
            $request->validate(['archivo' => ['required', ...ArchivosPrivados::reglas()]], ArchivosPrivados::mensajes('archivo')
                + ['archivo.required' => 'Adjunta el archivo (JPG, PNG o PDF de hasta 10 MB).']);
            $documento = $documentos->subir($request->user(), $activo, $request->only(['tipo', 'titulo', 'vence', 'token_envio']), $request->file('archivo'));
        } catch (ValidationException $e) {
            throw $e->errorBag('documento')->redirectTo(route('activos.show', $activo).'#documentos');
        }

        return redirect()->to(route('activos.show', $activo).'#documentos')->with('status', "Documento «{$documento->titulo}» agregado.");
    }

    public function retirar(Request $request, DocumentoActivo $documento, GestionDocumentosActivo $documentos): RedirectResponse
    {
        Gate::authorize('gestionarDocumentos', $documento->activo);
        try {
            $documentos->retirar($request->user(), $documento, $request->input('motivo_retiro'));
        } catch (ValidationException $e) {
            throw $e->errorBag('retiro-'.$documento->id);
        }

        return redirect()->to(route('activos.show', $documento->activo_id).'#documentos')->with('status', 'Documento retirado; se conserva en el historial.');
    }

    public function descargar(DocumentoActivo $documento): StreamedResponse
    {
        Gate::authorize('view', $documento->activo);

        return ArchivosPrivados::descargar($documento->ruta, $documento->nombre_original, $documento->mime);
    }
}
