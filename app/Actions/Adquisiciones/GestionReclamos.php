<?php

namespace App\Actions\Adquisiciones;

use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Enums\EstadoReclamo;
use App\Models\LineaOrdenCompra;
use App\Models\Material;
use App\Models\ReclamoProveedor;
use App\Models\ReporteDefectoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reclamo al proveedor (versión reducida). Se abre al recibir material defectuoso (o desde un defecto confirmado),
 * ligado a la compra, el lote y la cantidad. El Supervisor lo envía y registra la respuesta del proveedor: sustitución
 * (ingresa un lote nuevo), reembolso (lo confirma el Supervisor financiero) o rechazo. El Supervisor lo cierra.
 */
class GestionReclamos
{
    public function __construct(private RegistrarMovimientoMaterial $inventario) {}

    /** Alta interna (recepción con defectos), dentro de la transacción de quien la llama. */
    public function abrir(User $actor, array $datos): ReclamoProveedor
    {
        $reclamo = (new ReclamoProveedor)->forceFill($datos + ['estado' => EstadoReclamo::Abierto, 'abierto_por_id' => $actor->id]);
        $reclamo->save();
        $reclamo->forceFill(['codigo' => sprintf('REC-%06d', $reclamo->id)])->save();

        return $reclamo;
    }

    /** Desde un defecto confirmado en la tarea: el Supervisor que custodia el material abre el reclamo. */
    public function abrirDesdeDefecto(User $actor, ReporteDefectoMaterial $reporte, ?int $proveedorId, mixed $cantidad): ReclamoProveedor
    {
        return DB::transaction(function () use ($actor, $reporte, $proveedorId, $cantidad) {
            $reporte = ReporteDefectoMaterial::query()->with('lote.material')->lockForUpdate()->findOrFail($reporte->id);
            Gate::forUser($actor)->authorize('gestiona', $reporte->lote->material);
            if ($reporte->estado !== ReporteDefectoMaterial::CONFIRMADO || ReclamoProveedor::query()->where('reporte_defecto_material_id', $reporte->id)->exists()) {
                throw ValidationException::withMessages(['reclamo' => 'Se reclama un defecto confirmado y una sola vez.']);
            }
            $cantidad = Dinero::cantidad($cantidad) ?? throw ValidationException::withMessages(['cantidad' => 'Indica la cantidad reclamada.']);

            return $this->abrir($actor, ['proveedor_id' => $proveedorId, 'material_id' => $reporte->lote->material_id, 'lote' => $reporte->lote->lote,
                'reporte_defecto_material_id' => $reporte->id, 'cantidad' => $cantidad, 'motivo' => "Defecto confirmado {$reporte->codigo}: {$reporte->descripcion}"]);
        });
    }

    public function enviar(User $actor, ReclamoProveedor $reclamo): ReclamoProveedor
    {
        return $this->cambiar($actor, $reclamo, 'gestionar', [EstadoReclamo::Abierto], fn (ReclamoProveedor $r) => $r->forceFill([
            'estado' => EstadoReclamo::Enviado, 'enviado_por_id' => $actor->id, 'enviado_at' => now()]));
    }

    /**
     * Respuesta del proveedor. sustitucion: cantidad (hasta lo reclamado) y lote nuevo; reembolso: importe; rechazo:
     * observaciones.
     */
    public function responder(User $actor, ReclamoProveedor $reclamo, string $respuesta, array $datos): ReclamoProveedor
    {
        return $this->cambiar($actor, $reclamo, 'gestionar', [EstadoReclamo::Enviado], function (ReclamoProveedor $r) use ($actor, $respuesta, $datos) {
            $comun = ['respuesta' => $respuesta, 'respuesta_por_id' => $actor->id, 'respuesta_at' => now(),
                'observaciones' => is_string($datos['observaciones'] ?? null) && trim($datos['observaciones']) !== '' ? trim($datos['observaciones']) : null];
            match ($respuesta) {
                'sustitucion' => $this->sustituir($actor, $r, $datos, $comun),
                'reembolso' => $r->forceFill($comun + ['estado' => EstadoReclamo::ReembolsoPendiente,
                    'importe_reembolso' => Dinero::monto($datos['importe'] ?? null) ?? throw ValidationException::withMessages(['importe' => 'Indica el importe del reembolso.'])]),
                'rechazo' => $comun['observaciones'] === null
                    ? throw ValidationException::withMessages(['observaciones' => 'Indica lo que respondió el proveedor.'])
                    : $r->forceFill($comun + ['estado' => EstadoReclamo::Rechazado]),
                default => throw ValidationException::withMessages(['respuesta' => 'Respuesta no válida.']),
            };
        });
    }

    /** El reembolso lo confirma el Supervisor financiero. */
    public function confirmarReembolso(User $actor, ReclamoProveedor $reclamo): ReclamoProveedor
    {
        return $this->cambiar($actor, $reclamo, 'confirmarReembolso', [EstadoReclamo::ReembolsoPendiente], fn (ReclamoProveedor $r) => $r->forceFill([
            'estado' => EstadoReclamo::ReembolsoConfirmado, 'reembolso_confirmado_por_id' => $actor->id, 'reembolso_confirmado_at' => now()]));
    }

    public function cerrar(User $actor, ReclamoProveedor $reclamo): ReclamoProveedor
    {
        return $this->cambiar($actor, $reclamo, 'gestionar', [EstadoReclamo::SustitucionRecibida, EstadoReclamo::ReembolsoConfirmado, EstadoReclamo::Rechazado],
            fn (ReclamoProveedor $r) => $r->forceFill(['estado' => EstadoReclamo::Cerrado, 'cerrado_por_id' => $actor->id, 'cerrado_at' => now()]));
    }

    private function sustituir(User $actor, ReclamoProveedor $r, array $datos, array $comun): void
    {
        $cantidad = Dinero::cantidad($datos['cantidad'] ?? null);
        if ($cantidad === null || Cantidades::mayorQue($cantidad, $r->cantidad)) {
            throw ValidationException::withMessages(['cantidad' => 'Indica la cantidad sustituida, hasta lo reclamado.']);
        }
        $lote = is_string($datos['lote'] ?? null) && trim($datos['lote']) !== '' ? mb_substr(trim($datos['lote']), 0, 40) : null;
        $vence = is_string($datos['vence'] ?? null) && $datos['vence'] !== '' ? $datos['vence'] : null;
        if ($r->linea_orden_compra_id !== null) {
            app(GestionCompras::class)->recibirSustitucion($actor, LineaOrdenCompra::query()->findOrFail($r->linea_orden_compra_id), $cantidad, $lote, $vence, $r->codigo);
        } elseif ($r->material_id !== null) {
            $material = Material::query()->findOrFail($r->material_id);
            $this->inventario->entrada($actor, $material, ['cantidad' => $cantidad, 'referencia' => $r->codigo, 'token_envio' => (string) Str::uuid()]
                + ($material->controla_lotes ? ['lote' => $lote, 'vence' => $vence] : []));
        }
        $r->forceFill($comun + ['estado' => EstadoReclamo::SustitucionRecibida, 'cantidad_sustituida' => $cantidad, 'lote_sustitucion' => $lote]);
    }

    /** @param list<EstadoReclamo> $estados */
    private function cambiar(User $actor, ReclamoProveedor $reclamo, string $permiso, array $estados, callable $cambio): ReclamoProveedor
    {
        return DB::transaction(function () use ($actor, $reclamo, $permiso, $estados, $cambio) {
            $actual = ReclamoProveedor::query()->lockForUpdate()->findOrFail($reclamo->id);
            Gate::forUser($actor)->authorize($permiso, $actual);
            if (! in_array($actual->estado, $estados, true)) {
                throw ValidationException::withMessages(['reclamo' => 'Acción no disponible en el estado «'.$actual->estado->etiqueta().'».']);
            }
            $cambio($actual);
            $actual->save();

            return $actual;
        });
    }
}
