<?php

namespace App\Http\Controllers\Reportes;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reportes\ConsultarReporteSolicitud;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Concurrencia\LecturaConsistente;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\DefinicionReporte;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Reportes\DocumentoReporte;
use App\Support\Reportes\GeneradorPdf;
use App\Support\Reportes\GeneradorXlsx;
use App\Support\Reportes\ResolverFiltrosReporte;
use App\Support\Zona;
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
        [$total, $filas, $totales] = $this->leer($reporte, fn () => [
            $reporte->contar($actor, $filtros),
            $reporte->filas($actor, $filtros, ($pagina - 1) * CatalogoReportes::POR_PAGINA, CatalogoReportes::POR_PAGINA),
            $reporte->totales($actor, $filtros),
        ]);
        $consulta = ['reporte' => $clave] + $filtros->consulta();
        $paginas = new LengthAwarePaginator($filas, $total, CatalogoReportes::POR_PAGINA, $pagina,
            ['path' => route('reportes.index'), 'query' => $consulta]);

        return view('reportes.index', [
            'disponibles' => $disponibles, 'reporte' => $reporte, 'filtros' => $filtros, 'columnas' => $reporte->columnas($actor),
            'paginas' => $paginas, 'totales' => $totales, 'descripcionFiltros' => $filtros->descripcion($reporte),
            'alcance' => CatalogoReportes::alcance($actor), 'generado' => CarbonImmutable::now(Zona::ZONA),
            'exportar' => fn (string $formato) => route('reportes.exportar', ['reporte' => $clave, 'formato' => $formato] + $filtros->consulta()),
            'infraestructuras' => in_array('infraestructura', $reporte->filtros(), true)
                ? InfraestructuraCritica::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']) : collect(),
            // Plan v4: opciones de los filtros ampliados, solo dentro del alcance de la cuenta.
            'opcionesFiltros' => [
                'activos' => in_array('activo', $reporte->filtros(), true) ? Activo::query()->visiblePara($actor)->orderBy('codigo')->limit(1000)->get(['id', 'codigo', 'nombre', 'infraestructura_id']) : collect(),
                'tipos' => in_array('tipo_activo', $reporte->filtros(), true) ? TipoActivo::query()->orderBy('nombre')->get(['id', 'nombre']) : collect(),
                'personas' => in_array('persona', $reporte->filtros(), true) ? ResolverFiltrosReporte::personasVisibles($actor) : collect(),
                'empresas' => in_array('empresa', $reporte->filtros(), true) ? Proveedor::query()->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial', 'clase']) : collect(),
                'proyectos' => in_array('proyecto', $reporte->filtros(), true) ? ProyectoInfraestructura::query()->visiblePara($actor)->orderByDesc('id')->limit(1000)->get(['id', 'codigo', 'nombre']) : collect(),
            ],
        ]);
    }

    public function exportar(ConsultarReporteSolicitud $request, string $reporte, string $formato, RegistrarAuditoria $auditoria): Response|RedirectResponse
    {
        $actor = $request->user();
        $definicion = $this->autorizar($actor, $reporte);
        $filtros = $this->resolver->resolver($definicion, $actor, $request->validated());
        $limite = CatalogoReportes::limite($formato);
        // El conteo y el documento (totales y filas) se materializan juntos; la auditoría y la generación quedan fuera.
        [$unidades, $documento] = $this->leer($definicion, function () use ($definicion, $actor, $filtros, $limite) {
            $unidades = $definicion->contar($actor, $filtros);

            return [$unidades, $unidades > $limite ? null : DocumentoReporte::crear($definicion, $actor, $filtros)->cargar($actor, $filtros, $unidades)];
        });
        if ($documento === null) {
            $auditoria->registrarExportacion($actor, $reporte, $formato, $unidades, 'rechazada_limite');

            return redirect()->route('reportes.index', ['reporte' => $reporte] + $filtros->consulta())->withErrors(['exportacion' => "El reporte tiene {$unidades} {$definicion->unidad()} y el límite para ".strtoupper($formato)." es {$limite}. Reduce el período o añade filtros."]);
        }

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

    /**
     * E2.3C.2: los reportes que lo declaran leen conteo, filas y totales en una sola fotografía (LecturaConsistente);
     * los demás se leen como antes. La función solo devuelve datos ya materializados.
     *
     * @template T
     *
     * @param  callable(): T  $lectura
     * @return T
     */
    private function leer(DefinicionReporte $reporte, callable $lectura): mixed
    {
        return $reporte->lecturaConsistente() ? LecturaConsistente::ejecutar($lectura) : $lectura();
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
