<?php

namespace App\Actions\Adquisiciones;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoFacturaCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\FacturaCompra;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PagoCompra;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Adquisiciones, etapa 2 (docs/ADQUISICIONES_ETAPA2.md): facturas del proveedor contra lo recibido y sus pagos.
 *
 * - Lo facturado (sin anuladas) no supera lo recibido (el gasto ya registrado en cada recepción).
 * - El número de factura es único por proveedor (sin distinguir mayúsculas ni espacios).
 * - Paga el Supervisor de la infraestructura de la compra (ajuste del asesor, FacturaCompraPolicy::pagar); puede ser
 *   quien registró la factura cuando la infraestructura tiene un solo Supervisor. Los pagos no superan su saldo.
 * - D-1: la factura final menor que lo recibido registra un ajuste (gasto negativo) por la diferencia: el gasto
 *   ejecutado queda igual a lo facturado y la orden no conserva saldo por facturar.
 * - Pagar NO crea un segundo gasto: el gasto presupuestario se registró al recibir. La factura y el pago solo
 *   documentan la obligación y su cancelación (gasto 700 con pagos 400 + 300: costo 700, saldo 0).
 */
class GestionFacturasCompra
{
    use UtilidadesCompra;

    public function __construct(private RegistrarAuditoria $auditoria, private NotificarEvento $avisos) {}

    /** @param  array<string, mixed>  $datos  numero, fecha_emision, importe, token_envio */
    public function registrar(User $actor, OrdenCompra $orden, array $datos, ?UploadedFile $documento = null): FacturaCompra
    {
        $token = $this->token($datos);
        $numero = $this->texto($datos['numero'] ?? null, 'numero', 1, 60, 'Indica el número de la factura (hasta 60 caracteres).');
        $clave = mb_strtoupper((string) preg_replace('/\s+/u', '', $numero));
        $importe = Dinero::monto($datos['importe'] ?? null)
            ?? throw ValidationException::withMessages(['importe' => 'Indica el importe de la factura (mayor que cero, hasta 2 decimales).']);

        $factura = $this->conDocumento($documento, 'compras/facturas', fn (?array $archivo) => DB::transaction(function () use ($actor, $orden, $datos, $token, $numero, $clave, $importe, $archivo) {
            $previa = FacturaCompra::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return (int) $previa->registrada_por_id === $actor->id ? $previa : $this->tokenUsado();
            }
            $orden = OrdenCompra::query()->with('recepciones')->lockForUpdate()->findOrFail($orden->id);
            Gate::forUser($actor)->authorize('facturar', $orden);
            $fecha = $this->fecha($datos['fecha_emision'] ?? null, 'fecha_emision', 'Indica la fecha de emisión: desde la emisión de la orden y hasta hoy.',
                $orden->emitida_at?->timezone(Zona::ZONA)->toDateString(), $this->hoy());
            if (FacturaCompra::query()->where('proveedor_id', $orden->proveedor_id)->where('numero_clave', $clave)->exists()) {
                throw ValidationException::withMessages(['numero' => 'Este proveedor ya tiene registrada una factura con ese número.']);
            }
            $recibido = Dinero::sumar($orden->recepciones->map(fn ($r) => (string) $r->importe));
            $facturado = Dinero::sumar(FacturaCompra::query()->where('orden_compra_id', $orden->id)
                ->where('estado', '!=', EstadoFacturaCompra::Anulada)->pluck('importe')->map(fn ($v) => (string) $v));
            $disponible = Dinero::restar(Dinero::restar($recibido, $facturado), self::ajustado($orden));
            if (BigDecimal::of($importe)->isGreaterThan($disponible)) {
                throw ValidationException::withMessages(['importe' => 'Supera lo recibido pendiente de facturar ('.Dinero::conMoneda($orden->moneda?->codigo, $disponible).').']);
            }

            $factura = (new FacturaCompra)->forceFill([
                'orden_compra_id' => $orden->id, 'proveedor_id' => $orden->proveedor_id, 'numero' => $numero, 'numero_clave' => $clave,
                'fecha_emision' => $fecha, 'importe' => $importe, 'estado' => EstadoFacturaCompra::Registrada,
                'registrada_por_id' => $actor->id, 'token_envio' => $token,
            ] + $this->columnasDocumento($archivo));
            $factura->save();
            $factura->forceFill(['codigo' => sprintf('FC-%d-%06d', (int) substr($this->hoy(), 0, 4), $factura->id)])->save();
            $this->auditoria->registrarCompra('compra.factura_registrada', $orden, $actor, array_values(array_filter(['factura', $archivo ? 'documento' : null])), [
                'factura_id' => ['antes' => null, 'despues' => $factura->id],
            ]);
            // D-1: factura final menor que lo recibido → ajuste por la diferencia en el presupuesto de la infraestructura.
            $diferencia = Dinero::restar($disponible, $importe);
            if (! empty($datos['final']) && BigDecimal::of($diferencia)->isGreaterThan(0)) {
                $presupuesto = $orden->presupuesto()->firstOrFail();
                $ajuste = GestionPresupuestoAnual::movimiento($actor, $presupuesto, (int) $orden->infraestructura_id, 'compra', TipoMovimientoPresupuesto::Gasto,
                    'Ajuste: factura final '.$factura->codigo.' menor que lo recibido en '.$orden->codigo, $fecha,
                    -PresupuestoAnual::centavos($diferencia), null, ['orden_compra_id' => $orden->id]);
                $this->auditoria->registrarCompra('compra.ajuste_factura_final', $orden, $actor, ['factura', 'movimiento'], [
                    'factura_id' => ['antes' => null, 'despues' => $factura->id], 'movimiento_id' => ['antes' => null, 'despues' => $ajuste->id]]);
            }
            $this->avisarPago($orden, $factura, $actor);

            return $factura;
        }));

        return $factura;
    }

    /** @param  array<string, mixed>  $datos  fecha, importe, referencia, token_envio */
    public function pagar(User $actor, FacturaCompra $factura, array $datos): PagoCompra
    {
        $token = $this->token($datos);
        $importe = Dinero::monto($datos['importe'] ?? null)
            ?? throw ValidationException::withMessages(['importe' => 'Indica el importe pagado (mayor que cero, hasta 2 decimales).']);
        $referencia = $this->texto($datos['referencia'] ?? null, 'referencia', 3, 100, 'Indica la referencia del pago (transferencia, cheque; de 3 a 100 caracteres).');

        return $this->conDocumento(null, 'compras/pagos', fn () => DB::transaction(function () use ($actor, $factura, $datos, $token, $importe, $referencia) {
            $previo = PagoCompra::query()->where('token_envio', $token)->first();
            if ($previo !== null) {
                return (int) $previo->registrado_por_id === $actor->id ? $previo : $this->tokenUsado();
            }
            $factura = FacturaCompra::query()->with(['orden.moneda', 'pagos'])->lockForUpdate()->findOrFail($factura->id);
            Gate::forUser($actor)->authorize('pagar', $factura);
            $fecha = $this->fecha($datos['fecha'] ?? null, 'fecha', 'Indica la fecha del pago: desde la emisión de la factura y hasta hoy.',
                $factura->fecha_emision->toDateString(), $this->hoy());
            $saldo = $factura->saldo();
            if (BigDecimal::of($importe)->isGreaterThan($saldo)) {
                throw ValidationException::withMessages(['importe' => 'Supera el saldo de la factura ('.Dinero::conMoneda($factura->orden?->moneda?->codigo, $saldo).').']);
            }
            $pago = (new PagoCompra)->forceFill(['factura_compra_id' => $factura->id, 'fecha' => $fecha, 'importe' => $importe,
                'referencia' => $referencia, 'registrado_por_id' => $actor->id, 'token_envio' => $token]);
            $pago->save();
            $pago->forceFill(['codigo' => sprintf('PG-%d-%06d', (int) substr($this->hoy(), 0, 4), $pago->id)])->save();
            $pagada = Dinero::iguales($importe, $saldo);
            if ($pagada) {
                $factura->forceFill(['estado' => EstadoFacturaCompra::Pagada])->save();
            }
            $this->auditoria->registrarCompra('compra.pago_registrado', $factura->orden, $actor, ['pago', 'factura'], [
                'pago_id' => ['antes' => null, 'despues' => $pago->id], 'factura_id' => ['antes' => $factura->id, 'despues' => $factura->id],
            ]);

            return $pago;
        }));
    }

    public function anular(User $actor, FacturaCompra $factura, ?string $motivo): FacturaCompra
    {
        $motivo = $this->texto($motivo, 'motivo_anulacion', 10, 1000, 'Explica por qué se anula la factura (de 10 a 1000 caracteres).');

        return DB::transaction(function () use ($actor, $factura, $motivo) {
            $factura = FacturaCompra::query()->with('orden')->lockForUpdate()->findOrFail($factura->id);
            Gate::forUser($actor)->authorize('anular', $factura);
            $factura->forceFill(['estado' => EstadoFacturaCompra::Anulada, 'motivo_anulacion' => $motivo, 'anulada_por_id' => $actor->id])->save();
            $this->auditoria->registrarCompra('compra.factura_anulada', $factura->orden, $actor, ['factura', 'motivo'], [
                'factura_id' => ['antes' => $factura->id, 'despues' => $factura->id],
            ]);

            return $factura;
        });
    }

    /** Aviso a los Supervisores de la infraestructura: la factura queda por pagar. */
    private function avisarPago(OrdenCompra $orden, FacturaCompra $factura, User $actor): void
    {
        $destinatarios = app(AlcanceInfraestructura::class)->idsSupervisores($orden->infraestructura_id, $actor);
        $this->avisos->despuesDelCommit('compra.factura', 'orden_compra', (int) $orden->id, 'factura:'.$factura->id, $destinatarios, $actor,
            "Factura por pagar en {$orden->codigo}", "Factura {$factura->numero} del proveedor, registrada por {$actor->name}.");
    }

    /** D-1: monto ya ajustado de la orden (gastos negativos por facturas finales menores que lo recibido), positivo. */
    public static function ajustado(OrdenCompra $orden): string
    {
        $ajustes = MovimientoPresupuesto::query()->where('orden_compra_id', $orden->id)->where('tipo', TipoMovimientoPresupuesto::Gasto->value)
            ->where('monto', '<', 0)->pluck('monto')->map(fn ($v) => ltrim((string) $v, '-'));

        return Dinero::sumar($ajustes);
    }
}
