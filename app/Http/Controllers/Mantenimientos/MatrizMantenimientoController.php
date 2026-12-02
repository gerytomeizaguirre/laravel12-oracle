<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Support\Mantenimientos\MatrizMantenimiento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Matriz anual de mantenimiento preventivo: vista previa y descarga .xlsx con el mismo alcance de consulta. */
class MatrizMantenimientoController extends Controller
{
    public function index(Request $request, MatrizMantenimiento $matriz): View
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $anio = $this->anio($request);

        return view('matriz-mantenimiento.index', ['datos' => $matriz->datos($request->user(), $anio)]);
    }

    public function descargar(Request $request, MatrizMantenimiento $matriz): BinaryFileResponse
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $anio = $this->anio($request);
        $directorio = storage_path('app/private/tmp-matriz/'.Str::uuid());
        File::ensureDirectoryExists($directorio);
        $archivo = $matriz->generar($matriz->datos($request->user(), $anio), $directorio);

        return response()->download($archivo, 'matriz-mantenimiento-'.$anio.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    private function anio(Request $request): int
    {
        return (int) ($request->validate(['anio' => ['nullable', 'integer', 'between:2000,2100']])['anio'] ?? now(Operacion::ZONA)->year);
    }
}
