<?php

namespace App\Http\Controllers\Operaciones;

use App\Actions\Operaciones\DecidirAutorizacion;
use App\Actions\Operaciones\SolicitarAutorizacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\DecidirAutorizacionSolicitud;
use App\Http\Requests\Operaciones\SolicitarAutorizacionSolicitud;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use Illuminate\Http\RedirectResponse;

/** M5.3: solicitudes de autorización de órdenes y sus decisiones. La lógica vive en las acciones. */
class AutorizacionOperacionController extends Controller
{
    public function store(SolicitarAutorizacionSolicitud $request, Operacion $operacion, SolicitarAutorizacion $solicitar): RedirectResponse
    {
        $solicitud = $solicitar->ejecutar($request->user(), $operacion, $request->tipo(), $request->observaciones());

        return redirect()->to(route('operaciones.show', $operacion).'#autorizacion')
            ->with('status', "Solicitud de autorización n.º {$solicitud->numero} enviada. La ejecución sigue bloqueada hasta que un aprobador la apruebe.");
    }

    public function decidir(DecidirAutorizacionSolicitud $request, Operacion $operacion, SolicitudAutorizacion $solicitud, DecidirAutorizacion $decidir): RedirectResponse
    {
        $solicitud = $decidir->ejecutar($request->user(), $operacion, $solicitud, $request->decision(), $request->motivo());
        if ($solicitud->tipo === TipoAutorizacion::Presupuestaria) {
            // M10.1: misma decisión M5.3; el resultado se consulta en el presupuesto de la orden.
            $version = $solicitud->alcance['version_numero'] ?? null;

            return redirect()->route('operaciones.presupuesto.show', $operacion)->with('status', match ($solicitud->estado) {
                EstadoSolicitudAutorizacion::Aprobada => "Versión {$version} del presupuesto aprobada: es el monto autorizado de la orden.",
                EstadoSolicitudAutorizacion::Devuelta => "Versión {$version} del presupuesto devuelta para corregir.",
                default => "Versión {$version} del presupuesto rechazada.",
            });
        }
        $mensaje = match ($solicitud->estado) {
            EstadoSolicitudAutorizacion::Aprobada => "Solicitud n.º {$solicitud->numero} aprobada: la orden puede iniciar su ejecución.",
            EstadoSolicitudAutorizacion::Devuelta => "Solicitud n.º {$solicitud->numero} devuelta para corregir.",
            default => "Solicitud n.º {$solicitud->numero} rechazada.",
        };

        return redirect()->to(route('operaciones.show', $operacion).'#autorizacion')->with('status', $mensaje);
    }
}
