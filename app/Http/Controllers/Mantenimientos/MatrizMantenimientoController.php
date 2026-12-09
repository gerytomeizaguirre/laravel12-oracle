<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Mantenimientos\MatrizMantenimiento;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Zona;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Matriz de activos críticos (plan v4: misma estructura que la planilla de referencia): vista previa y descarga .xlsx con
 * el mismo alcance de consulta y los mismos filtros (año, infraestructura, activo, tipo de activo, ejecución interna o
 * externa, persona y empresa). Un ID fuera del alcance se rechaza sin revelar nada.
 */
class MatrizMantenimientoController extends Controller
{
    public function index(Request $request, MatrizMantenimiento $matriz): View
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        [$anio, $filtros, $opciones] = $this->filtros($request);

        return view('matriz-mantenimiento.index', ['datos' => $matriz->datos($request->user(), $anio, $filtros), 'opciones' => $opciones]);
    }

    /**
     * Fase 1 (H): el archivo se genera en un subdirectorio temporal privado (DirectorioTemporal), como los reportes M11,
     * y se borra junto con su carpeta aunque falle la generación.
     */
    public function descargar(Request $request, MatrizMantenimiento $matriz): Response
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        [$anio, $filtros, $opciones] = $this->filtros($request);
        $datos = $matriz->datos($request->user(), $anio, $filtros);
        $descripcion = $this->describir($filtros, $opciones);
        $contenido = DirectorioTemporal::usar(fn (string $directorio) => file_get_contents($matriz->generar($datos, $directorio, $descripcion)));

        return response($contenido, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="matriz-activos-criticos-'.$anio.'.xlsx"',
            'Content-Length' => (string) strlen($contenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0',
        ]);
    }

    /** C-5: la misma matriz en PDF (A3 horizontal), con los mismos filtros y alcance. */
    public function pdf(Request $request, MatrizMantenimiento $matriz): Response
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        [$anio, $filtros, $opciones] = $this->filtros($request);
        $datos = $matriz->datos($request->user(), $anio, $filtros);
        $contenido = DirectorioTemporal::usar(fn (string $directorio) => $matriz->pdf($datos, $directorio, $this->describir($filtros, $opciones)));

        return response($contenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="matriz-activos-criticos-'.$anio.'.pdf"',
            'Content-Length' => (string) strlen($contenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0',
        ]);
    }

    /** @return array{0: int, 1: array<string, int|string|null>, 2: array<string, mixed>} */
    private function filtros(Request $request): array
    {
        $v = $request->validate([
            'anio' => ['nullable', 'integer', 'between:2000,2100'], 'infraestructura' => ['nullable', 'integer', 'min:1'],
            'activo' => ['nullable', 'integer', 'min:1'], 'tipo_activo' => ['nullable', 'integer', 'min:1'],
            'ejecucion' => ['nullable', Rule::in(['interna', 'externa'])], 'persona' => ['nullable', 'integer', 'min:1'], 'empresa' => ['nullable', 'integer', 'min:1'],
        ]);
        $actor = $request->user();
        $infraestructuras = InfraestructuraCritica::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
        if (isset($v['infraestructura']) && ! $infraestructuras->contains('id', (int) $v['infraestructura'])) {
            abort(403);
        }
        $activos = Activo::query()->visiblePara($actor)->orderBy('codigo')->limit(1000)->get(['id', 'codigo', 'nombre', 'infraestructura_id']);
        if (isset($v['activo']) && ! $activos->contains('id', (int) $v['activo'])) {
            abort(403);
        }
        $filtros = ['infraestructura' => isset($v['infraestructura']) ? (int) $v['infraestructura'] : null, 'activo' => isset($v['activo']) ? (int) $v['activo'] : null,
            'tipo_activo' => isset($v['tipo_activo']) ? (int) $v['tipo_activo'] : null, 'ejecucion' => $v['ejecucion'] ?? null,
            'persona' => isset($v['persona']) ? (int) $v['persona'] : null, 'empresa' => isset($v['empresa']) ? (int) $v['empresa'] : null];

        return [(int) ($v['anio'] ?? now(Zona::ZONA)->year), $filtros, [
            'infraestructuras' => $infraestructuras, 'activos' => $activos,
            'tipos' => TipoActivo::query()->orderBy('nombre')->get(['id', 'nombre']),
            'personas' => User::query()->where('activo', true)->where('rol', 'operador')->orderBy('name')->get(['id', 'name']),
            'empresas' => Proveedor::query()->contratistas()->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']),
        ]];
    }

    private function describir(array $filtros, array $opciones): string
    {
        $partes = array_filter([
            $filtros['infraestructura'] ? 'Infraestructura: '.$opciones['infraestructuras']->firstWhere('id', $filtros['infraestructura'])?->nombre : null,
            $filtros['activo'] ? 'Activo: '.$opciones['activos']->firstWhere('id', $filtros['activo'])?->nombre : null,
            $filtros['tipo_activo'] ? 'Tipo: '.$opciones['tipos']->firstWhere('id', $filtros['tipo_activo'])?->nombre : null,
            $filtros['ejecucion'] ? ($filtros['ejecucion'] === 'externa' ? 'Solo empresa externa' : 'Solo personal interno') : null,
            $filtros['persona'] ? 'Responsable: '.$opciones['personas']->firstWhere('id', $filtros['persona'])?->name : null,
            $filtros['empresa'] ? 'Empresa: '.$opciones['empresas']->firstWhere('id', $filtros['empresa'])?->nombre : null,
        ]);

        return implode(' · ', $partes);
    }
}
