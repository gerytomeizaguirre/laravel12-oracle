<?php

namespace App\Actions\Adquisiciones;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoFacturaCompra;
use App\Models\FacturaCompra;
use App\Models\Operacion;
use App\Models\OrdenCompra;
use App\Models\PagoCompra;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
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
 * - Paga un Supervisor del área distinto de quien registró la factura; los pagos no superan su saldo.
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
                $orden->emitida_at?->timezone(Operacion::ZONA)->toDateString(), $this->hoy());
            if (FacturaCompra::query()->where('proveedor_id', $orden->proveedor_id)->where('numero_clave', $clave)->exists()) {
                throw ValidationException::withMessages(['numero' => 'Este proveedor ya tiene registrada una factura con ese número.']);
            }
            $recibido = Dinero::sumar($orden->recepciones->map(fn ($r) => (string) $r->importe));
            $facturado = Dinero::sumar(FacturaCompra::query()->where('orden_compra_id', $orden->id)
                ->where('estado', '!=', EstadoFacturaCompra::Anulada)->pluck('importe')->map(fn ($v) => (string) $v));
            $disponible = Dinero::restar($recibido, $facturado);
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

    /** Aviso a los otros Supervisores del área con el proceso asignado: la factura queda por pagar. */
    private function avisarPago(OrdenCompra $orden, FacturaCompra $factura, User $actor): void
    {
        $destinatarios = User::query()->where('activo', true)->where('id', '!=', $actor->id)
            ->whereHas('areasSupervisadas', fn ($q) => $q->where('areas.id', $orden->area_id))
            ->whereIn('id', DB::table('proceso_usuario')->where('proceso_id', $orden->proceso_id)->where('activo', true)->select('user_id'))
            ->pluck('id');
        $this->avisos->despuesDelCommit('compra.factura', 'orden_compra', (int) $orden->id, 'factura:'.$factura->id, $destinatarios, $actor,
            "Factura por pagar en {$orden->codigo}", "Factura {$factura->numero} del proveedor, registrada por {$actor->name}.");
    }
}
