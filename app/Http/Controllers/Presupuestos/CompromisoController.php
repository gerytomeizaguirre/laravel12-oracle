<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\ActivarCompromiso;
use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\CrearCompromiso;
use App\Actions\Presupuestos\GestionCierreCompromiso;
use App\Actions\Presupuestos\VincularContratoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Presupuestos\CompromisoSolicitud;
use App\Models\Operacion;
use App\Support\Presupuestos\Dinero;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

    public function ajustar(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, AjustarCompromiso $ajustar, GestionCierreCompromiso $gestion): RedirectResponse
    {
        $tipo = TipoMovimientoCompromiso::from($request->validated('tipo'));
        // D-14: la reducción devuelve saldo a la disponibilidad; se solicita y la autoriza un aprobador independiente.
        if ($tipo === TipoMovimientoCompromiso::Reduccion) {
            $this->conBolsa($operacion, fn () => $gestion->solicitar($request->user(), $operacion, $compromiso, $tipo, $request->validated('motivo'),
                $request->validated('token_envio'), $request->validated('importe'), $request->file('archivo')));

            return $this->volver($operacion, 'Solicitud de reducción registrada. El compromiso no cambia hasta que la autorice un aprobador económico independiente.');
        }
        $resultado = $this->conBolsa($operacion, fn () => $ajustar->ejecutar($request->user(), $operacion, $compromiso, $tipo, $request->validated('importe'),
            $request->validated('motivo'), $request->validated('token_envio')));

        return $this->volver($operacion, "{$tipo->etiqueta()} registrado: el compromiso {$resultado->codigo} queda en ".Dinero::formatear($resultado->importe_vigente).'.');
    }

    /** D-14: el gestor solicita liberar o cancelar; el compromiso no cambia hasta la autorización independiente. */
    public function cerrar(CompromisoSolicitud $request, Operacion $operacion, int $compromiso, GestionCierreCompromiso $gestion): RedirectResponse
    {
        $tipo = TipoMovimientoCompromiso::from($request->validated('tipo'));
        $this->conBolsa($operacion, fn () => $gestion->solicitar($request->user(), $operacion, $compromiso, $tipo, $request->validated('motivo'),
            $request->validated('token_envio'), null, $request->file('archivo')));

        return $this->volver($operacion, "Solicitud de {$tipo->etiqueta()} registrada. El compromiso no cambia hasta que la autorice un aprobador económico independiente.");
    }

    public function autorizarCierre(Request $request, Operacion $operacion, int $compromiso, int $solicitud, GestionCierreCompromiso $gestion): RedirectResponse
    {
        Gate::authorize('autorizarCierreCompromiso', $operacion);
        $token = $this->conBolsa($operacion, fn () => $request->validate(['token_envio' => ['required', 'uuid']]))['token_envio'];
        $resultado = $this->conBolsa($operacion, fn () => $gestion->autorizar($request->user(), $operacion, $compromiso, $solicitud, $token));

        return $this->volver($operacion, "Compromiso {$resultado->codigo} {$resultado->estado->etiqueta()}: su saldo vuelve a estar disponible. Se conservan el importe original y el historial.");
    }

    public function retirarCierre(Request $request, Operacion $operacion, int $compromiso, int $solicitud, GestionCierreCompromiso $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $token = $this->conBolsa($operacion, fn () => $request->validate(['token_envio' => ['required', 'uuid']]))['token_envio'];
        $this->conBolsa($operacion, fn () => $gestion->retirar($request->user(), $operacion, $compromiso, $solicitud, $token));

        return $this->volver($operacion, 'Solicitud retirada; se conserva en el historial.');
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
