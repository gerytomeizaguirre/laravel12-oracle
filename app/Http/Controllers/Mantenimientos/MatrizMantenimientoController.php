<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Support\Mantenimientos\MatrizMantenimiento;
use App\Support\Reportes\DirectorioTemporal;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Matriz anual de mantenimiento preventivo: vista previa y descarga .xlsx con el mismo alcance de consulta. */
class MatrizMantenimientoController extends Controller
{
    public function index(Request $request, MatrizMantenimiento $matriz): View
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $anio = $this->anio($request);

        return view('matriz-mantenimiento.index', ['datos' => $matriz->datos($request->user(), $anio)]);
    }

    /**
     * Fase 1 (H): el archivo se genera en un subdirectorio temporal privado (DirectorioTemporal), como los reportes M11,
     * y se borra junto con su carpeta aunque falle la generación. Antes quedaban carpetas en storage/app/private.
     */
    public function descargar(Request $request, MatrizMantenimiento $matriz): Response
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $anio = $this->anio($request);
        $datos = $matriz->datos($request->user(), $anio);
        $contenido = DirectorioTemporal::usar(fn (string $directorio) => file_get_contents($matriz->generar($datos, $directorio)));

        return response($contenido, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="matriz-mantenimiento-'.$anio.'.xlsx"',
            'Content-Length' => (string) strlen($contenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0',
        ]);
    }

    private function anio(Request $request): int
    {
        return (int) ($request->validate(['anio' => ['nullable', 'integer', 'between:2000,2100']])['anio'] ?? now(Operacion::ZONA)->year);
    }
}
