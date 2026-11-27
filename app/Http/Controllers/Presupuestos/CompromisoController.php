<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\ActivarCompromiso;
use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\CerrarCompromiso;
use App\Actions\Presupuestos\CrearCompromiso;
use App\Actions\Presupuestos\VincularContratoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Presupuestos\CompromisoSolicitud;
use App\Models\Operacion;
use App\Support\Presupuestos\Dinero;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/** M10.2 (RF-081): compromisos económicos de la orden, gestionados desde su presupuesto (UX-45). */
class CompromisoController extends Controller
{
    public function store(CompromisoSolicitud $request, Operacion $operacion, CrearCompromiso $crear): RedirectResponse
    {
        $compromiso = $this->conBolsa($operacion, fn () => $crear->ejecutar($request->user(), $operacion, [
            'concepto' => $request->validated('concepto'), 'referencia' => $request->validated('referencia'),
            'importe' => $request->validated('importe'), 'token_envio' => $request->validated('token_envio'),
            'partida_presupuesto_id' => $request->validated('partida_presupuesto_id') === null ? null : (int) $request->validated('partida_presupuesto_id'),
            'contrato_id' => $request->validated('contrato_id') === null ? null : (int) $request->validated('contrato_id'),
        ]));

        return $this->volver($operacion, "Compromiso {$compromiso->codigo} registrado como propuesto: todavía no consume disponibilidad. Actívalo para comprometer el importe.");
    }

    public function activar(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, ActivarCompromiso $activar): RedirectResponse
    {
        $resultado = $this->conBolsa($operacion, fn () => $activar->ejecutar($request->user(), $operacion, $compromiso, $request->validated('token_envio')));

        return $this->volver($operacion, "Compromiso {$resultado->codigo} activo por ".Dinero::formatear($resultado->importe_vigente).'. Comprometido no significa gastado ni pagado.');
    }

    public function ajustar(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, AjustarCompromiso $ajustar): RedirectResponse
    {
        $tipo = TipoMovimientoCompromiso::from($request->validated('tipo'));
        $resultado = $this->conBolsa($operacion, fn () => $ajustar->ejecutar($request->user(), $operacion, $compromiso, $tipo, $request->validated('importe'),
            $request->validated('motivo'), $request->validated('token_envio')));

        return $this->volver($operacion, "{$tipo->etiqueta()} registrado: el compromiso {$resultado->codigo} queda en ".Dinero::formatear($resultado->importe_vigente).'.');
    }

    public function cerrar(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, CerrarCompromiso $cerrar): RedirectResponse
    {
        $tipo = TipoMovimientoCompromiso::from($request->validated('tipo'));
        $resultado = $this->conBolsa($operacion, fn () => $cerrar->ejecutar($request->user(), $operacion, $compromiso, $tipo, $request->validated('motivo'), $request->validated('token_envio')));

        return $this->volver($operacion, "Compromiso {$resultado->codigo} {$resultado->estado->etiqueta()}: su saldo vuelve a estar disponible. Se conservan el importe original y el historial.");
    }

    public function contrato(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, VincularContratoCompromiso $vincular): RedirectResponse
    {
        $resultado = $this->conBolsa($operacion, fn () => $vincular->ejecutar($request->user(), $operacion, $compromiso, (int) $request->validated('contrato_id'), $request->validated('token_envio')));

        return $this->volver($operacion, "Compromiso {$resultado->codigo} vinculado al contrato. El valor del contrato no se suma aparte.");
    }

    /** Las reglas de negocio responden en la bolsa «compromiso», junto a su formulario. */
    private function conBolsa(Operacion $operacion, Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (ValidationException $error) {
            throw $error->errorBag('compromiso')->redirectTo(route('operaciones.presupuesto.show', $operacion).'#compromisos');
        }
    }

    private function volver(Operacion $operacion, string $mensaje): RedirectResponse
    {
        return redirect()->to(route('operaciones.presupuesto.show', $operacion).'#compromisos')->with('status', $mensaje);
    }
}
