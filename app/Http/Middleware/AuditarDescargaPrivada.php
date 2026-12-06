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
        'proveedores.documentos.descargar' => ['documentos_proveedor', 'documento', 'contractual_economica', null],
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
