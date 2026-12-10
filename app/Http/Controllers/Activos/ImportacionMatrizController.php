<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\ImportarMatrizActivos;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Support\Activos\PlantillaMatriz;
use App\Support\ArchivosPrivados;
use App\Support\Reportes\DirectorioTemporal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan v4: importar la matriz de activos críticos (.xlsx) en tres pasos: subir, revisar la vista previa y confirmar.
 * El archivo se guarda en el disco privado con nombre generado mientras dura la revisión y se borra al confirmar o
 * cancelar. Solo el Administrador.
 */
class ImportacionMatrizController extends Controller
{
    private const CARPETA = 'importaciones-matriz';

    public function create(Request $request): View
    {
        $this->autorizar($request);

        return view('activos.importar-matriz', ['vista' => null]);
    }

    /** Plantilla .xlsx con la estructura que lee la importación, filas de ejemplo e instrucciones. */
    public function plantilla(Request $request): Response
    {
        $this->autorizar($request);
        $contenido = DirectorioTemporal::usar(fn (string $directorio) => (string) file_get_contents(PlantillaMatriz::generar($directorio)));

        return response($contenido, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.PlantillaMatriz::ARCHIVO.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function previsualizar(Request $request, ImportarMatrizActivos $importar): View
    {
        $this->autorizar($request);
        $request->validate(['archivo' => ['required', 'file', 'max:5120', 'mimes:xlsx',
            'mimetypes:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/octet-stream']],
            ['archivo.required' => 'Elige la planilla .xlsx de la matriz.', 'archivo.mimes' => 'El archivo debe ser una planilla de Excel (.xlsx).',
                'archivo.max' => 'La planilla no puede superar 5 MB.']);
        $this->limpiarPendiente($request);
        $token = (string) Str::uuid();
        $ruta = self::CARPETA.'/'.$token.'.xlsx';
        Storage::disk(ArchivosPrivados::DISCO)->putFileAs(self::CARPETA, $request->file('archivo'), $token.'.xlsx');
        try {
            $vista = $importar->leer(Storage::disk(ArchivosPrivados::DISCO)->path($ruta));
        } catch (\Throwable $e) {
            Storage::disk(ArchivosPrivados::DISCO)->delete($ruta);
            throw $e;
        }
        $request->session()->put('importacion_matriz', $token);

        return view('activos.importar-matriz', ['vista' => $vista, 'token' => $token,
            'nombre' => mb_substr((string) $request->file('archivo')->getClientOriginalName(), 0, 120)]);
    }

    public function confirmar(Request $request, ImportarMatrizActivos $importar): RedirectResponse
    {
        $this->autorizar($request);
        $token = (string) $request->validate(['token' => ['required', 'uuid']])['token'];
        abort_unless(hash_equals((string) $request->session()->get('importacion_matriz'), $token), 419, 'La vista previa expiró: vuelve a subir la planilla.');
        $ruta = self::CARPETA.'/'.$token.'.xlsx';
        $disco = Storage::disk(ArchivosPrivados::DISCO);
        abort_unless($disco->exists($ruta), 419, 'La vista previa expiró: vuelve a subir la planilla.');
        try {
            $resultado = $importar->importar($request->user(), $importar->leer($disco->path($ruta)));
        } finally {
            $disco->delete($ruta);
            $request->session()->forget('importacion_matriz');
        }

        return redirect()->route('infraestructuras.index')->with('status', sprintf(
            'Matriz importada: %d infraestructura(s), %d tipo(s) de activo, %d activo(s), %d plan(es) preventivo(s) y %d tarea(s) nuevos%s. Asigna ahora los Supervisores de cada infraestructura.',
            $resultado['infraestructuras'], $resultado['tipos'], $resultado['activos'], $resultado['planes'], $resultado['tareas'],
            $resultado['reutilizados'] > 0 ? ' ('.$resultado['reutilizados'].' ya existían y se reutilizaron)' : ''));
    }

    public function cancelar(Request $request): RedirectResponse
    {
        $this->autorizar($request);
        $this->limpiarPendiente($request);

        return redirect()->route('activos.importar-matriz.create')->with('status', 'Importación cancelada.');
    }

    private function limpiarPendiente(Request $request): void
    {
        $anterior = $request->session()->pull('importacion_matriz');
        if (is_string($anterior) && Str::isUuid($anterior)) {
            Storage::disk(ArchivosPrivados::DISCO)->delete(self::CARPETA.'/'.$anterior.'.xlsx');
        }
    }

    private function autorizar(Request $request): void
    {
        abort_unless($request->user()->puedeAcceder() && $request->user()->rolDefinido() === Rol::Administrador, 403);
    }
}
