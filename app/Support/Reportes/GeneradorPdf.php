<?php

namespace App\Support\Reportes;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF auténtico con dompdf a partir de una vista Blade (todo el contenido dinámico se escapa con {{ }}). Sin recursos remotos,
 * sin JavaScript ni PHP embebido, sin imágenes ni rutas de archivos; la fuente es Helvetica (estándar PDF, cubre el español).
 * La caché de fuentes y los temporales de dompdf van al directorio temporal de la generación, que se borra al terminar.
 */
class GeneradorPdf
{
    public function generar(DocumentoReporte $documento, string $directorio): string
    {
        $opciones = (new Options)
            ->setIsRemoteEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsPdfAEnabled(false)
            ->setDefaultFont('Helvetica')
            ->setTempDir($directorio)
            ->setFontCache($directorio);

        $pdf = new Dompdf($opciones);
        $pdf->loadHtml(view('reportes.pdf', ['documento' => $documento])->render(), 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->addInfo('Title', $documento->reporte->titulo());
        $pdf->addInfo('Creator', 'SIGO');
        $pdf->addInfo('Author', 'SIGO');
        $pdf->render();

        $lienzo = $pdf->getCanvas();
        $fuente = $pdf->getFontMetrics()->getFont('Helvetica');
        $lienzo->page_text($lienzo->get_width() - 120, $lienzo->get_height() - 24, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fuente, 8, [0.35, 0.35, 0.35]);
        $lienzo->page_text(36, $lienzo->get_height() - 24, $documento->reporte->titulo().' · '.$documento->generadoTexto(), $fuente, 8, [0.35, 0.35, 0.35]);

        return (string) $pdf->output();
    }
}
