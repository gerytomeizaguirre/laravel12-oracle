<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Registra solo descargas privadas efectivamente autorizadas, sin rutas, nombres ni contenido del archivo. */
class AuditarDescargaPrivada
{
    private const RUTAS = [
        'actividades.evidencias.show' => ['evidencias', 'evidencia', 'operativa', null],
        'tickets.evidencias.show' => ['evidencias_ticket', 'evidencia', 'operativa', null],
        'proyectos.entregables.evidencias.descargar' => ['evidencias_entregable', 'evidencia', 'contractual_tecnica', null],
        'proveedores.documentos.descargar' => ['documentos_proveedor', 'documento', 'contractual_economica', null],
        'contratos.documentos.descargar' => ['documentos_contrato', 'documento', 'contractual_economica', 'version_contrato'],
        'contratos.garantias.documentos.descargar' => ['documentos_garantia', 'documento', 'contractual_economica', null],
        'operaciones.presupuesto.gastos.comprobantes.download' => ['comprobantes_gasto', 'comprobante', 'contractual_economica', null],
        'operaciones.presupuesto.pagos.comprobantes.download' => ['comprobantes_pago', 'comprobante', 'contractual_economica', null],
        'operaciones.presupuesto.evidencias-correccion.download' => ['evidencias_correccion_economica', 'evidencia', 'contractual_economica', null],
        'inspecciones.foto' => ['fotos_inspeccion', 'foto', 'operativa', null],
        'activos.documentos.descargar' => ['documentos_activo', 'documento', 'operativa', null],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $ruta = $request->route()?->getName();
        $configuracion = self::RUTAS[$ruta] ?? null;
        $respuesta = $next($request);
        if ($configuracion === null || ! $respuesta instanceof StreamedResponse || $respuesta->getStatusCode() !== 200
            || $request->user() === null) {
            return $respuesta;
        }

        [$tabla, $parametro, $clase, $campoVersion] = $configuracion;
        $valor = $request->route($parametro);
        $id = (int) ($valor instanceof Model ? $valor->getKey() : $valor);
        if ($id < 1) {
            return $respuesta;
        }
        $version = $campoVersion === null ? 1 : (int) DB::table($tabla)->where('id', $id)->value($campoVersion);
        if ($tabla === 'evidencias') {
            $meta = DB::table('evidencias')->where('id', $id)->first(['clasificacion', 'numero_version']);
            $clase = $meta?->clasificacion ?? 'sin_clasificacion_historica';
            $version = $meta?->numero_version;
        }
        DB::table('eventos_auditoria')->insert([
            'user_id' => null, 'actor_id' => $request->user()->id,
            'entidad_tipo' => 'documento', 'entidad_id' => $id,
            'accion' => 'documento.descarga', 'campos' => '[]',
            'valores' => json_encode(['fuente' => $tabla, 'version' => $version, 'clase' => $clase,
                'resultado' => 'autorizada'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $respuesta;
    }
}
