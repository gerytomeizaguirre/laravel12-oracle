<?php

namespace App\Actions\Adquisiciones;

use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCotizacion;
use App\Models\CotizacionCompra;
use App\Models\LineaCotizacionCompra;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Adquisiciones, etapa 2 (docs/ADQUISICIONES_ETAPA2.md): cotizaciones de proveedores homologados para una solicitud
 * aprobada, con precio por línea, validez y documento opcional. Una cotización vigente por proveedor; se descarta con
 * motivo y nunca se borra. La adjudicación ocurre al emitir la orden (GestionCompras::emitirOrden, D-33).
 */
class GestionCotizaciones
{
    use UtilidadesCompra;

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  proveedor_id, validez, plazo_entrega_dias, precios[linea_solicitud_id], observaciones, token_envio */
    public function registrar(User $actor, SolicitudCompra $solicitud, array $datos, ?UploadedFile $documento = null): CotizacionCompra
    {
        $token = $this->token($datos);
        $hoy = $this->hoy();
        $validez = $this->fecha($datos['validez'] ?? null, 'validez', 'Indica hasta qué fecha es válida la cotización (desde hoy y hasta un año).',
            $hoy, now(Operacion::ZONA)->addYear()->toDateString());
        $plazo = is_string($datos['plazo_entrega_dias'] ?? null) && ctype_digit($datos['plazo_entrega_dias']) ? (int) $datos['plazo_entrega_dias'] : -1;
        if ($plazo < 0 || $plazo > 365) {
            throw ValidationException::withMessages(['plazo_entrega_dias' => 'Indica el plazo de entrega en días (de 0 a 365).']);
        }
        $observaciones = $this->texto($datos['observaciones'] ?? null, 'observaciones', 0, 2000, 'Máximo 2000 caracteres.');

        return $this->conDocumento($documento, 'compras/cotizaciones', fn (?array $archivo) => DB::transaction(function () use ($actor, $solicitud, $datos, $token, $validez, $plazo, $observaciones, $archivo, $hoy) {
            $previa = CotizacionCompra::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return (int) $previa->registrada_por_id === $actor->id ? $previa : $this->tokenUsado();
            }
            $solicitud = SolicitudCompra::query()->with('lineas')->lockForUpdate()->findOrFail($solicitud->id);
            Gate::forUser($actor)->authorize('cotizar', $solicitud);
            $proveedor = ($id = $this->id($datos['proveedor_id'] ?? null)) === null ? null : Proveedor::query()->find($id);
            if ($proveedor === null || ! GestionHomologaciones::homologadoPara($proveedor, (int) $solicitud->area_id, (int) $solicitud->proceso_id)) {
                throw ValidationException::withMessages(['proveedor_id' => 'Selecciona un proveedor activo homologado para el área y el proceso de la solicitud.']);
            }
            if (CotizacionCompra::query()->where('solicitud_compra_id', $solicitud->id)->where('proveedor_id', $proveedor->id)
                ->where('estado', EstadoCotizacion::Vigente)->exists()) {
                throw ValidationException::withMessages(['proveedor_id' => 'Este proveedor ya tiene una cotización vigente para la solicitud: descártala antes de registrar otra.']);
            }
            // Se cotiza en la moneda del presupuesto anual, la misma en que se emite y compromete la orden.
            $presupuesto = PresupuestoAnual::query()->where('anio', (int) substr($hoy, 0, 4))->first()
                ?? throw ValidationException::withMessages(['precios' => 'No hay presupuesto anual '.substr($hoy, 0, 4).': no se puede cotizar en su moneda.']);

            $precios = is_array($datos['precios'] ?? null) ? $datos['precios'] : [];
            $filas = [];
            $total = BigDecimal::zero()->toScale(2);
            foreach ($solicitud->lineas as $linea) {
                $precio = Dinero::precio($precios[$linea->id] ?? null);
                if ($precio === null || ! BigDecimal::of($precio)->isPositive()) {
                    throw ValidationException::withMessages(["precios.{$linea->id}" => "Indica el precio unitario cotizado de «{$linea->descripcion}» (mayor que cero, hasta 4 decimales)."]);
                }
                $importe = Dinero::importe((string) Cantidades::de($linea->cantidad), $precio);
                $total = $total->plus($importe);
                $filas[] = [$linea, $precio, $importe];
            }
            if (Dinero::excedeMaximo((string) $total)) {
                throw ValidationException::withMessages(['precios' => 'El total supera el máximo admitido.']);
            }

            $cotizacion = (new CotizacionCompra)->forceFill([
                'solicitud_compra_id' => $solicitud->id, 'proveedor_id' => $proveedor->id, 'moneda_id' => $presupuesto->moneda_id,
                'validez' => $validez, 'plazo_entrega_dias' => $plazo, 'total' => (string) $total, 'observaciones' => $observaciones,
                'estado' => EstadoCotizacion::Vigente, 'registrada_por_id' => $actor->id, 'token_envio' => $token,
            ] + $this->columnasDocumento($archivo));
            $cotizacion->save();
            $cotizacion->forceFill(['codigo' => sprintf('CT-%d-%06d', (int) substr($hoy, 0, 4), $cotizacion->id)])->save();
            foreach ($filas as [$linea, $precio, $importe]) {
                (new LineaCotizacionCompra)->forceFill(['cotizacion_compra_id' => $cotizacion->id, 'linea_solicitud_compra_id' => $linea->id,
                    'precio_unitario' => $precio, 'importe' => $importe])->save();
            }
            $this->auditoria->registrarCompra('compra.cotizada', $solicitud, $actor, array_values(array_filter(['cotizacion', 'proveedor_id', 'validez',
                $archivo ? 'documento' : null])), [
                    'cotizacion_id' => ['antes' => null, 'despues' => $cotizacion->id], 'proveedor_id' => ['antes' => null, 'despues' => $proveedor->id],
                ]);

            return $cotizacion;
        }));
    }

    public function descartar(User $actor, CotizacionCompra $cotizacion, ?string $motivo): CotizacionCompra
    {
        $motivo = $this->texto($motivo, 'motivo_descarte', 10, 1000, 'Explica por qué se descarta (de 10 a 1000 caracteres).');

        return DB::transaction(function () use ($actor, $cotizacion, $motivo) {
            $cotizacion = CotizacionCompra::query()->with('solicitud')->lockForUpdate()->findOrFail($cotizacion->id);
            Gate::forUser($actor)->authorize('descartar', $cotizacion);
            $cotizacion->forceFill(['estado' => EstadoCotizacion::Descartada, 'motivo_descarte' => $motivo])->save();
            $this->auditoria->registrarCompra('compra.cotizacion_descartada', $cotizacion->solicitud, $actor, ['cotizacion', 'motivo'], [
                'cotizacion_id' => ['antes' => $cotizacion->id, 'despues' => $cotizacion->id],
            ]);

            return $cotizacion;
        });
    }
}
