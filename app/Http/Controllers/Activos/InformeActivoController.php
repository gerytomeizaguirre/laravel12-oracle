<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Queries\Activos\InformeActivo;
use App\Support\Reportes\DirectorioTemporal;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Informe PDF de un activo, generado al vuelo con el alcance de quien lo pide; no se guarda ni se publica. La
 * exportación se audita como las de M11 (solo metadatos).
 */
class InformeActivoController extends Controller
{
    public function __invoke(Request $request, Activo $activo, InformeActivo $informe, RegistrarAuditoria $auditoria): Response
    {
        Gate::authorize('view', $activo);
        $datos = $informe->datos($request->user(), $activo) + ['generadoPor' => $request->user()->name, 'generado' => now()];
        $contenido = DirectorioTemporal::usar(function (string $directorio) use ($datos, $activo): string {
            $opciones = (new Options)->setIsRemoteEnabled(false)->setIsJavascriptEnabled(false)->setIsPhpEnabled(false)
                ->setDefaultFont('Helvetica')->setTempDir($directorio)->setFontCache($directorio);
            $pdf = new Dompdf($opciones);
            $pdf->loadHtml(view('activos.informe-pdf', $datos)->render(), 'UTF-8');
            $pdf->setPaper('A4', 'portrait');
            $pdf->addInfo('Title', 'Informe del activo '.$activo->codigo);
            $pdf->addInfo('Creator', 'SIGO');
            $pdf->render();
            $lienzo = $pdf->getCanvas();
            $fuente = $pdf->getFontMetrics()->getFont('Helvetica');
            $lienzo->page_text($lienzo->get_width() - 110, $lienzo->get_height() - 24, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fuente, 8, [0.35, 0.35, 0.35]);
            $lienzo->page_text(36, $lienzo->get_height() - 24, 'Informe del activo '.$activo->codigo, $fuente, 8, [0.35, 0.35, 0.35]);

            return (string) $pdf->output();
        });
        $auditoria->registrarExportacion($request->user(), 'informe_activo', 'pdf', 1, 'generado');

        return response($contenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="informe-activo-'.Str::slug($activo->codigo).'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
