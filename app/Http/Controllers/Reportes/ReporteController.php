<?php

namespace App\Http\Controllers\Reportes;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reportes\ConsultarReporteSolicitud;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\DefinicionReporte;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Reportes\DocumentoReporte;
use App\Support\Reportes\GeneradorPdf;
use App\Support\Reportes\GeneradorXlsx;
use App\Support\Reportes\ResolverFiltrosReporte;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * M11.3 (RF-094, UX-50): centro de reportes. En cada solicitud: autorizar el reporte → resolver filtros con el alcance actual
 * → contar → (exportar) generar con la misma definición que la vista previa. Nada se genera antes de autorizar, ningún
 * archivo se guarda de forma permanente y ninguna consulta escribe datos de negocio.
 */
class ReporteController extends Controller
{
    public function __construct(private CatalogoReportes $catalogo, private ResolverFiltrosReporte $resolver) {}

    public function index(ConsultarReporteSolicitud $request): View
    {
        $actor = $request->user();
        $disponibles = $this->catalogo->disponiblesPara($actor);
        $clave = $request->validated('reporte');
        if ($clave === null) {
            return view('reportes.index', ['disponibles' => $disponibles, 'reporte' => null, 'alcance' => CatalogoReportes::alcance($actor)]);
        }

        $reporte = $this->autorizar($actor, $clave);
        $filtros = $this->resolver->resolver($reporte, $actor, $request->validated());
        $pagina = (int) ($request->validated('page') ?? 1);
        $total = $reporte->contar($actor, $filtros);
        $consulta = ['reporte' => $clave] + $filtros->consulta();
        $paginas = new LengthAwarePaginator(
            $reporte->filas($actor, $filtros, ($pagina - 1) * CatalogoReportes::POR_PAGINA, CatalogoReportes::POR_PAGINA),
            $total, CatalogoReportes::POR_PAGINA, $pagina, ['path' => route('reportes.index'), 'query' => $consulta],
        );

        return view('reportes.index', [
            'disponibles' => $disponibles, 'reporte' => $reporte, 'filtros' => $filtros, 'columnas' => $reporte->columnas($actor),
            'paginas' => $paginas, 'totales' => $reporte->totales($actor, $filtros), 'descripcionFiltros' => $filtros->descripcion($reporte),
            'alcance' => CatalogoReportes::alcance($actor), 'generado' => CarbonImmutable::now(Operacion::ZONA),
            'exportar' => fn (string $formato) => route('reportes.exportar', ['reporte' => $clave, 'formato' => $formato] + $filtros->consulta()),
            'areas' => in_array('area', $reporte->filtros(), true) ? Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']) : collect(),
            'procesos' => in_array('proceso', $reporte->filtros(), true) ? Proceso::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'area_id', 'codigo', 'nombre']) : collect(),
            'proyectos' => in_array('proyecto', $reporte->filtros(), true) ? Proyecto::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo']) : collect(),
        ]);
    }

    public function exportar(ConsultarReporteSolicitud $request, string $reporte, string $formato, RegistrarAuditoria $auditoria): Response|RedirectResponse
    {
        $actor = $request->user();
        $definicion = $this->autorizar($actor, $reporte);
        $filtros = $this->resolver->resolver($definicion, $actor, $request->validated());
        $limite = CatalogoReportes::limite($formato);
        $unidades = $definicion->contar($actor, $filtros);
        if ($unidades > $limite) {
            $auditoria->registrarExportacion($actor, $reporte, $formato, $unidades, 'rechazada_limite');

            return redirect()->route('reportes.index', ['reporte' => $reporte] + $filtros->consulta())->withErrors(['exportacion' => "El reporte tiene {$unidades} {$definicion->unidad()} y el límite para ".strtoupper($formato)." es {$limite}. Reduce el período o añade filtros."]);
        }

        $documento = DocumentoReporte::crear($definicion, $actor, $filtros)->cargar($actor, $filtros, $unidades);
        $contenido = DirectorioTemporal::usar(fn (string $directorio) => $formato === 'pdf'
            ? app(GeneradorPdf::class)->generar($documento, $directorio)
            : file_get_contents(app(GeneradorXlsx::class)->generar($documento, $directorio)));
        $auditoria->registrarExportacion($actor, $reporte, $formato, count($documento->filas), 'generada');

        return response($contenido, 200, [
            'Content-Type' => $formato === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$documento->nombreArchivo($formato).'"',
            'Content-Length' => (string) strlen($contenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /** Reporte inexistente: 404; existente sin autorización para este usuario en este momento: 403 (antes de leer datos). */
    private function autorizar(User $actor, string $clave): DefinicionReporte
    {
        $reporte = $this->catalogo->obtener($clave);
        abort_if($reporte === null, 404);
        abort_unless($reporte->autorizado($actor), 403);

        return $reporte;
    }
}
