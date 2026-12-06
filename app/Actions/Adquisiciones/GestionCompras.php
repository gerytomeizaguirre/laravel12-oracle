<?php

namespace App\Actions\Adquisiciones;

use App\Actions\Inventario\GuardarMaterial;
use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCotizacion;
use App\Enums\EstadoOrdenCompra;
use App\Enums\EstadoSolicitudCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\CotizacionCompra;
use App\Models\LineaOrdenCompra;
use App\Models\LineaRecepcionCompra;
use App\Models\LineaSolicitudCompra;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\RecepcionCompra;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\SolicitudCompraPolicy;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\AvisosPresupuesto;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adquisiciones (etapa 1, docs/ADQUISICIONES_ETAPA1.md): solicitud → aprobación → orden de compra → recepción.
 *
 * - Cada acto se reautoriza con la fila bloqueada y se audita en la misma transacción.
 * - Emitir la orden compromete el presupuesto anual del área (D-29) por su total, si hay saldo disponible.
 * - Cada recepción registra el gasto que liquida ese compromiso por lo recibido (precio de la orden) y, para las líneas
 *   de material, la entrada de inventario al precio de compra (D-30). La última recepción liquida exactamente el saldo.
 * - Cerrar por lo recibido o anular (sin recepciones) libera el saldo no ejecutado del compromiso.
 * - Los formularios llevan `token_envio`: un reenvío devuelve lo ya registrado.
 */
class GestionCompras
{
    public const MAX_LINEAS = 20;

    public function __construct(private RegistrarAuditoria $auditoria, private NotificarEvento $avisos,
        private RegistrarMovimientoMaterial $inventario) {}

    /** @param  array<string, mixed>  $datos  proceso_id, justificacion, lineas[], token_envio */
    public function solicitar(User $actor, array $datos): SolicitudCompra
    {
        Gate::forUser($actor)->authorize('create', SolicitudCompra::class);
        $token = $this->token($datos);

        return $this->conToken(fn () => DB::transaction(function () use ($actor, $datos, $token) {
            $previa = SolicitudCompra::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return (int) $previa->solicitante_id === $actor->id ? $previa : $this->tokenUsado();
            }
            $procesoId = $this->id($datos['proceso_id'] ?? null);
            $proceso = $procesoId === null ? null : SolicitudCompraPolicy::procesosSolicitables($actor)->whereKey($procesoId)->first();
            if ($proceso === null) {
                throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de tus procesos activos.']);
            }
            $justificacion = $this->justificacion($datos);
            $lineas = $this->lineas($datos['lineas'] ?? null, (int) $proceso->area_id, (int) $proceso->id);
            $origen = $this->origen($actor, $datos, (int) $proceso->id);

            $solicitud = (new SolicitudCompra)->forceFill([
                'area_id' => $proceso->area_id, 'proceso_id' => $proceso->id, 'solicitante_id' => $actor->id,
                'justificacion' => $justificacion, 'estado' => EstadoSolicitudCompra::Enviada, 'version' => 1, 'token_envio' => $token,
            ]);
            $solicitud->save();
            $solicitud->forceFill(['codigo' => sprintf('SC-%d-%06d', now(Zona::ZONA)->year, $solicitud->id)])->save();
            $this->guardarLineas($solicitud, $lineas);
            if ($origen !== null) {
                // Compra pedida desde un ticket o un mantenimiento: vínculo en tabla aparte.
                DB::table('origenes_solicitud_compra')->insert($origen + ['solicitud_compra_id' => $solicitud->id, 'created_at' => now()]);
            }
            $this->auditoria->registrarCompra('compra.solicitada', $solicitud, $actor, array_values(array_filter(['codigo', 'area_id', 'proceso_id', 'justificacion', 'lineas', 'estado', $origen ? 'origen' : null])), [
                'codigo' => ['antes' => null, 'despues' => $solicitud->codigo], 'area_id' => ['antes' => null, 'despues' => $solicitud->area_id],
                'proceso_id' => ['antes' => null, 'despues' => $solicitud->proceso_id], 'estado' => ['antes' => null, 'despues' => 'enviada'],
            ]);
            $this->avisarSupervisores($solicitud, $actor);

            return $solicitud;
        }));
    }

    /** Corregir (incluso tras una devolución) y reenviar. @param  array<string, mixed>  $datos */
    public function corregir(User $actor, SolicitudCompra $solicitud, array $datos): SolicitudCompra
    {
        return DB::transaction(function () use ($actor, $solicitud, $datos) {
            $solicitud = SolicitudCompra::query()->lockForUpdate()->findOrFail($solicitud->id);
            Gate::forUser($actor)->authorize('modificar', $solicitud);
            $this->version($solicitud, $datos);
            $justificacion = $this->justificacion($datos);
            $lineas = $this->lineas($datos['lineas'] ?? null, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
            $antes = $solicitud->estado;
            LineaSolicitudCompra::query()->where('solicitud_compra_id', $solicitud->id)->delete();
            $this->guardarLineas($solicitud, $lineas);
            $solicitud->forceFill(['justificacion' => $justificacion, 'estado' => EstadoSolicitudCompra::Enviada,
                'decidida_por_id' => null, 'decidida_at' => null, 'version' => $solicitud->version + 1])->save();
            $this->auditoria->registrarCompra('compra.corregida', $solicitud, $actor, ['justificacion', 'lineas', 'estado', 'version'], [
                'estado' => ['antes' => $antes->value, 'despues' => 'enviada'], 'version' => ['antes' => $solicitud->version - 1, 'despues' => $solicitud->version],
            ]);
            if ($antes === EstadoSolicitudCompra::Devuelta) {
                $this->avisarSupervisores($solicitud, $actor);
            }

            return $solicitud;
        });
    }

    public function cancelar(User $actor, SolicitudCompra $solicitud, ?string $motivo): SolicitudCompra
    {
        $motivo = $this->motivo($motivo, 'motivo', 'Explica por qué cancelas la solicitud (de 10 a 1000 caracteres).');

        return DB::transaction(function () use ($actor, $solicitud, $motivo) {
            $solicitud = SolicitudCompra::query()->lockForUpdate()->findOrFail($solicitud->id);
            Gate::forUser($actor)->authorize('modificar', $solicitud);
            $antes = $solicitud->estado;
            $solicitud->forceFill(['estado' => EstadoSolicitudCompra::Cancelada, 'motivo_decision' => $motivo, 'version' => $solicitud->version + 1])->save();
            $this->auditoria->registrarCompra('compra.cancelada', $solicitud, $actor, ['estado', 'motivo'], [
                'estado' => ['antes' => $antes->value, 'despues' => 'cancelada'],
            ]);

            return $solicitud;
        });
    }

    /** Aprobar, devolver para corregir o rechazar. El motivo es obligatorio salvo al aprobar. */
    public function decidir(User $actor, SolicitudCompra $solicitud, string $decision, ?string $motivo): SolicitudCompra
    {
        $estado = match ($decision) {
            'aprobar' => EstadoSolicitudCompra::Aprobada,
            'devolver' => EstadoSolicitudCompra::Devuelta,
            'rechazar' => EstadoSolicitudCompra::Rechazada,
            default => throw ValidationException::withMessages(['decision' => 'Elige aprobar, devolver o rechazar.']),
        };
        $motivo = $estado === EstadoSolicitudCompra::Aprobada && ($motivo === null || trim($motivo) === '') ? null
            : $this->motivo($motivo, 'motivo_decision', 'Explica la decisión (de 10 a 1000 caracteres).');

        return DB::transaction(function () use ($actor, $solicitud, $estado, $motivo) {
            $solicitud = SolicitudCompra::query()->lockForUpdate()->findOrFail($solicitud->id);
            Gate::forUser($actor)->authorize('decidir', $solicitud);
            $solicitud->forceFill(['estado' => $estado, 'decidida_por_id' => $actor->id, 'decidida_at' => now(),
                'motivo_decision' => $motivo, 'version' => $solicitud->version + 1])->save();
            $this->auditoria->registrarCompra('compra.decidida', $solicitud, $actor, array_values(array_filter(['estado', $motivo !== null ? 'motivo' : null])), [
                'estado' => ['antes' => 'enviada', 'despues' => $estado->value],
            ]);
            $this->avisos->despuesDelCommit('compra.decidida', 'solicitud_compra', (int) $solicitud->id, $estado->value.':'.$solicitud->version,
                [(int) $solicitud->solicitante_id], $actor, "Solicitud {$solicitud->codigo}: {$estado->etiqueta()}",
                $motivo === null ? 'Tu solicitud de compra fue aprobada.' : mb_substr($motivo, 0, 300));

            return $solicitud;
        });
    }

    /**
     * Emite la orden de compra de una solicitud aprobada y compromete el presupuesto anual del área.
     *
     * @param  array<string, mixed>  $datos  proveedor_id, fecha_entrega, condiciones, precios[linea_solicitud_id], token_envio
     */
    public function emitirOrden(User $actor, SolicitudCompra $solicitud, array $datos): OrdenCompra
    {
        $token = $this->token($datos);

        $orden = $this->conToken(fn () => DB::transaction(function () use ($actor, $solicitud, $datos, $token) {
            $previa = OrdenCompra::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return (int) $previa->emitida_por_id === $actor->id ? $previa : $this->tokenUsado();
            }
            $solicitud = SolicitudCompra::query()->with('lineas')->lockForUpdate()->findOrFail($solicitud->id);
            Gate::forUser($actor)->authorize('emitirOrden', $solicitud);
            $areaId = (int) $solicitud->area_id;
            $procesoId = (int) $solicitud->proceso_id;

            // Etapa 2: adjudicar a una cotización fija el proveedor y los precios de la cotización.
            $cotizacion = null;
            if (($cotizacionId = $this->id($datos['cotizacion_id'] ?? null)) !== null) {
                $cotizacion = CotizacionCompra::query()->with('lineas')->where('solicitud_compra_id', $solicitud->id)->find($cotizacionId);
                if ($cotizacion === null || ! $cotizacion->adjudicable()) {
                    throw ValidationException::withMessages(['cotizacion_id' => 'Elige una cotización vigente (dentro de su validez) de esta solicitud.']);
                }
                $datos['proveedor_id'] = $cotizacion->proveedor_id;
                $datos['precios'] = $cotizacion->lineas->mapWithKeys(fn ($l) => [$l->linea_solicitud_compra_id => (string) $l->precio_unitario])->all();
            }

            $proveedor = ($id = $this->id($datos['proveedor_id'] ?? null)) === null ? null : Proveedor::query()->find($id);
            if ($proveedor === null || ! GestionHomologaciones::homologadoPara($proveedor, $areaId, $procesoId)) {
                throw ValidationException::withMessages(['proveedor_id' => 'Selecciona un proveedor activo homologado para el área y el proceso de la solicitud.']);
            }
            $hoy = now(Zona::ZONA)->toDateString();
            $entrega = is_string($datos['fecha_entrega'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $datos['fecha_entrega']) ? $datos['fecha_entrega'] : null;
            if ($entrega === null || ! checkdate((int) substr($entrega, 5, 2), (int) substr($entrega, 8, 2), (int) substr($entrega, 0, 4)) || $entrega < $hoy) {
                throw ValidationException::withMessages(['fecha_entrega' => 'Indica una fecha de entrega válida, desde hoy.']);
            }
            $condiciones = is_string($datos['condiciones'] ?? null) && trim($datos['condiciones']) !== '' ? trim($datos['condiciones']) : null;
            if ($condiciones !== null && mb_strlen($condiciones) > 2000) {
                throw ValidationException::withMessages(['condiciones' => 'Máximo 2000 caracteres.']);
            }
            $precios = is_array($datos['precios'] ?? null) ? $datos['precios'] : [];
            $filas = [];
            $total = BigDecimal::zero()->toScale(2);
            foreach ($solicitud->lineas as $linea) {
                $precio = Dinero::precio($precios[$linea->id] ?? null);
                if ($precio === null || ! BigDecimal::of($precio)->isPositive()) {
                    throw ValidationException::withMessages(["precios.{$linea->id}" => "Indica el precio unitario de «{$linea->descripcion}» (mayor que cero, hasta 4 decimales)."]);
                }
                $importe = Dinero::importe((string) Cantidades::de($linea->cantidad), $precio);
                $total = $total->plus($importe);
                $filas[] = [$linea, $precio, $importe];
            }
            if (Dinero::excedeMaximo((string) $total)) {
                throw ValidationException::withMessages(['precios' => 'El total supera el máximo admitido.']);
            }

            $presupuesto = PresupuestoAnual::query()->with(['asignaciones', 'movimientos', 'moneda'])->where('anio', (int) substr($hoy, 0, 4))->lockForUpdate()->first();
            if ($presupuesto === null || ! $presupuesto->asignaciones->firstWhere('area_id', $areaId)) {
                throw ValidationException::withMessages(['precios' => 'No hay presupuesto anual '.substr($hoy, 0, 4).' con asignación para el área: no se puede comprometer la compra.']);
            }
            $centavos = PresupuestoAnual::centavos((string) $total);
            $disponible = $presupuesto->balanceArea($areaId)['disponible'];
            if ($centavos > $disponible) {
                throw ValidationException::withMessages(['precios' => 'El total ('.PresupuestoAnual::formato($centavos, $presupuesto->moneda)
                    .') supera el saldo disponible del área ('.PresupuestoAnual::formato($disponible, $presupuesto->moneda).').']);
            }
            $motivoAdjudicacion = $this->adjudicacion($solicitud, $cotizacion, $presupuesto, (string) $total, $datos);

            $orden = (new OrdenCompra)->forceFill([
                'solicitud_compra_id' => $solicitud->id, 'area_id' => $areaId, 'proceso_id' => $procesoId, 'proveedor_id' => $proveedor->id,
                'presupuesto_anual_id' => $presupuesto->id, 'moneda_id' => $presupuesto->moneda_id, 'fecha_entrega' => $entrega,
                'cotizacion_compra_id' => $cotizacion?->id, 'motivo_adjudicacion' => $motivoAdjudicacion,
                'condiciones' => $condiciones, 'total' => (string) $total, 'estado' => EstadoOrdenCompra::Emitida,
                'emitida_por_id' => $actor->id, 'emitida_at' => now(), 'version' => 1, 'token_envio' => $token,
            ]);
            $orden->save();
            $orden->forceFill(['codigo' => sprintf('OC-%d-%06d', (int) substr($hoy, 0, 4), $orden->id)])->save();
            foreach ($filas as $i => [$linea, $precio, $importe]) {
                (new LineaOrdenCompra)->forceFill([
                    'orden_compra_id' => $orden->id, 'linea_solicitud_compra_id' => $linea->id, 'orden' => $i + 1, 'material_id' => $linea->material_id,
                    'descripcion' => $linea->descripcion, 'unidad' => $linea->unidad, 'cantidad' => (string) Cantidades::de($linea->cantidad),
                    'precio_unitario' => $precio, 'importe' => $importe, 'cantidad_recibida' => '0.000',
                ])->save();
            }
            $compromiso = $this->movimiento($actor, $presupuesto, $orden, TipoMovimientoPresupuesto::Compromiso, $centavos, null,
                "Orden de compra {$orden->codigo} · {$proveedor->razon_social}");
            $solicitud->forceFill(['estado' => EstadoSolicitudCompra::Atendida, 'version' => $solicitud->version + 1])->save();
            $this->auditoria->registrarCompra('compra.orden_emitida', $orden, $actor, array_values(array_filter(
                ['codigo', 'solicitud_id', 'proveedor_id', 'fecha_entrega', 'condiciones', 'lineas', 'total', 'estado', 'movimiento',
                    $cotizacion ? 'cotizacion' : null, $motivoAdjudicacion !== null ? 'adjudicacion' : null])), array_filter([
                        'codigo' => ['antes' => null, 'despues' => $orden->codigo], 'solicitud_id' => ['antes' => null, 'despues' => $solicitud->id],
                        'proveedor_id' => ['antes' => null, 'despues' => $proveedor->id], 'estado' => ['antes' => null, 'despues' => 'emitida'],
                        'movimiento_id' => ['antes' => null, 'despues' => $compromiso->id],
                        'cotizacion_id' => $cotizacion ? ['antes' => null, 'despues' => $cotizacion->id] : null,
                    ]));
            $this->auditoria->registrarCompra('compra.atendida', $solicitud, $actor, ['estado'], ['estado' => ['antes' => 'aprobada', 'despues' => 'atendida']]);

            return $orden;
        }));
        if ($orden->wasRecentlyCreated) {
            $this->avisoPresupuesto($orden->movimientosPresupuesto()->latest('id')->first());
        }

        return $orden;
    }

    /**
     * Recepción por línea (no más de lo pendiente). Registra el gasto que liquida el compromiso y las entradas de
     * inventario de las líneas de material.
     *
     * @param  array<string, mixed>  $datos  cantidades[linea_orden_id], conforme, observaciones, token_envio
     */
    public function recibir(User $actor, OrdenCompra $orden, array $datos): RecepcionCompra
    {
        $token = $this->token($datos);
        $conforme = filter_var($datos['conforme'] ?? false, FILTER_VALIDATE_BOOL);
        $observaciones = is_string($datos['observaciones'] ?? null) && trim($datos['observaciones']) !== '' ? trim($datos['observaciones']) : null;
        if (! $conforme && ($observaciones === null || mb_strlen($observaciones) < 10)) {
            throw ValidationException::withMessages(['observaciones' => 'Describe las diferencias encontradas (al menos 10 caracteres).']);
        }
        if ($observaciones !== null && mb_strlen($observaciones) > 2000) {
            throw ValidationException::withMessages(['observaciones' => 'Máximo 2000 caracteres.']);
        }

        $recepcion = $this->conToken(fn () => DB::transaction(function () use ($actor, $orden, $datos, $token, $conforme, $observaciones) {
            $previa = RecepcionCompra::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return (int) $previa->recibida_por_id === $actor->id ? $previa : $this->tokenUsado();
            }
            $orden = OrdenCompra::query()->with(['lineas.material', 'movimientosPresupuesto'])->lockForUpdate()->findOrFail($orden->id);
            Gate::forUser($actor)->authorize('recibir', $orden);
            $cantidades = is_array($datos['cantidades'] ?? null) ? $datos['cantidades'] : [];
            // Versión reducida: lo recibido con defectos se separa (no entra al inventario ni al gasto) y abre un reclamo.
            $defectuosas = is_array($datos['defectuosas'] ?? null) ? $datos['defectuosas'] : [];
            $leer = function (mixed $valor, string $campo): string {
                if ($valor === null || $valor === '' || preg_match('/^0+(\.0+)?$/', (string) $valor)) {
                    return '0';
                }

                return Dinero::cantidad($valor) ?? throw ValidationException::withMessages([$campo => 'Usa una cantidad con punto decimal y hasta 3 decimales.']);
            };
            $recibir = [];
            $separar = [];
            foreach ($orden->lineas as $linea) {
                $cantidad = $leer($cantidades[$linea->id] ?? null, "cantidades.{$linea->id}");
                $defecto = $leer($defectuosas[$linea->id] ?? null, "defectuosas.{$linea->id}");
                if (Cantidades::mayorQue(Cantidades::sumar($cantidad, $defecto), $linea->pendiente())) {
                    throw ValidationException::withMessages(["cantidades.{$linea->id}" => "No puedes recibir más de lo pendiente de «{$linea->descripcion}» ("
                            .Dinero::formatearCantidad($linea->pendiente())." {$linea->unidad}), sumando lo conforme y lo defectuoso."]);
                }
                if (Cantidades::mayorQue($cantidad, 0)) {
                    $recibir[] = [$linea, $cantidad];
                }
                if (Cantidades::mayorQue($defecto, 0)) {
                    $separar[$linea->id] = $defecto;
                }
            }
            if ($recibir === [] && $separar === []) {
                throw ValidationException::withMessages(['cantidades' => 'Indica la cantidad recibida de al menos una línea.']);
            }
            if ($separar !== [] && ($observaciones === null || mb_strlen($observaciones) < 10)) {
                throw ValidationException::withMessages(['observaciones' => 'Describe el defecto encontrado (al menos 10 caracteres).']);
            }
            $conforme = $conforme && $separar === [];

            $completa = true;
            $importe = BigDecimal::zero()->toScale(2);
            foreach ($orden->lineas as $linea) {
                $fila = collect($recibir)->first(fn ($r) => $r[0]->is($linea));
                $nueva = Cantidades::sumar($fila === null ? '0' : $fila[1], $separar[$linea->id] ?? '0');
                // Lo defectuoso sin resolver deja la orden parcial: su compromiso no se liquida hasta el reclamo.
                if (Cantidades::mayorQue($linea->pendiente(), $nueva) || isset($separar[$linea->id])
                    || Cantidades::mayorQue($linea->cantidad_defectuosa ?? '0', $linea->cantidad_sustituida ?? '0')) {
                    $completa = false;
                }
            }
            foreach ($recibir as [$linea, $cantidad]) {
                $importe = $importe->plus(Dinero::importe($cantidad, (string) Cantidades::costo($linea->precio_unitario)));
            }
            $compromiso = $orden->compromiso() ?? throw ValidationException::withMessages(['cantidades' => 'La orden no tiene compromiso presupuestario.']);
            $pendienteCompromiso = PresupuestoAnual::centavos($compromiso->monto)
                - $orden->movimientosPresupuesto->where('compromiso_origen_id', $compromiso->id)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
            // La última recepción liquida exactamente el saldo del compromiso (sin diferencias de redondeo por línea).
            $centavos = $completa ? $pendienteCompromiso : min(PresupuestoAnual::centavos((string) $importe), $pendienteCompromiso);

            $recepcion = (new RecepcionCompra)->forceFill([
                'orden_compra_id' => $orden->id, 'conforme' => $conforme, 'observaciones' => $observaciones,
                'importe' => number_format($centavos / 100, 2, '.', ''), 'recibida_por_id' => $actor->id, 'token_envio' => $token,
            ]);
            $recepcion->save();
            $recepcion->forceFill(['codigo' => sprintf('RC-%d-%06d', now(Zona::ZONA)->year, $recepcion->id)])->save();

            foreach ($recibir as [$linea, $cantidad]) {
                $movimientoMaterial = null;
                if ($linea->material_id !== null) {
                    $material = $linea->material;
                    if ($material === null || ! $material->activo) {
                        throw ValidationException::withMessages(["cantidades.{$linea->id}" => 'El material de esta línea está inactivo: reactívalo antes de recibirlo.']);
                    }
                    $mismaMoneda = (int) $material->moneda_id === (int) $orden->moneda_id;
                    // Etapa 2: los materiales con control de lotes indican lote (y vencimiento) en cada línea recibida.
                    $lote = $material->controla_lotes ? ['lote' => $datos['lotes'][$linea->id] ?? null, 'vence' => $datos['vences'][$linea->id] ?? null] : [];
                    try {
                        $movimientoMaterial = $this->inventario->entrada($actor, $material, [
                            'cantidad' => $cantidad, 'costo_unitario' => $mismaMoneda ? (string) Cantidades::costo($linea->precio_unitario) : null,
                            'referencia' => "{$orden->codigo} · {$recepcion->codigo}", 'token_envio' => (string) Str::uuid(),
                        ] + $lote);
                    } catch (ValidationException $e) {
                        $campo = array_key_first($e->errors());
                        throw ValidationException::withMessages([(in_array($campo, ['lote', 'vence'], true) ? "lotes.{$linea->id}" : "cantidades.{$linea->id}") => (string) collect($e->errors())->flatten()->first()]);
                    }
                }
                (new LineaRecepcionCompra)->forceFill(['recepcion_compra_id' => $recepcion->id, 'linea_orden_compra_id' => $linea->id,
                    'cantidad' => $cantidad, 'movimiento_material_id' => $movimientoMaterial?->id])->save();
                $linea->forceFill(['cantidad_recibida' => Cantidades::sumar($linea->cantidad_recibida, $cantidad)])->save();
            }
            foreach ($separar as $lineaId => $defecto) {
                $linea = $orden->lineas->firstWhere('id', $lineaId);
                $fila = LineaRecepcionCompra::query()->where('recepcion_compra_id', $recepcion->id)->where('linea_orden_compra_id', $lineaId)->first()
                    ?? (new LineaRecepcionCompra)->forceFill(['recepcion_compra_id' => $recepcion->id, 'linea_orden_compra_id' => $lineaId, 'cantidad' => '0']);
                $fila->forceFill(['cantidad_defectuosa' => $defecto])->save();
                $linea->forceFill(['cantidad_defectuosa' => Cantidades::sumar($linea->cantidad_defectuosa ?? '0', $defecto)])->save();
                app(GestionReclamos::class)->abrir($actor, [
                    'orden_compra_id' => $orden->id, 'linea_orden_compra_id' => $linea->id, 'proveedor_id' => $orden->proveedor_id,
                    'material_id' => $linea->material_id, 'lote' => is_string($datos['lotes'][$linea->id] ?? null) ? mb_substr(trim($datos['lotes'][$linea->id]), 0, 40) : null,
                    'cantidad' => $defecto, 'motivo' => "Defectuoso en la recepción {$recepcion->codigo}: {$observaciones}",
                ]);
            }

            $gasto = $centavos > 0 ? $this->movimiento($actor, $orden->presupuesto()->firstOrFail(), $orden, TipoMovimientoPresupuesto::Gasto,
                $centavos, $compromiso->id, "Recepción {$recepcion->codigo} de {$orden->codigo}") : null;
            $antes = $orden->estado;
            $orden->forceFill(['estado' => $completa ? EstadoOrdenCompra::Recibida : EstadoOrdenCompra::RecibidaParcial,
                'version' => $orden->version + 1])->save();
            $this->auditoria->registrarCompra('compra.recibida', $orden, $actor, ['recepcion', 'estado', 'movimiento'], array_filter([
                'recepcion_id' => ['antes' => null, 'despues' => $recepcion->id], 'estado' => ['antes' => $antes->value, 'despues' => $orden->estado->value],
                'movimiento_id' => $gasto ? ['antes' => null, 'despues' => $gasto->id] : null,
            ]));
            $recepcion->setRelation('gasto', $gasto);

            return $recepcion;
        }));
        $this->avisoPresupuesto($recepcion->relationLoaded('gasto') ? $recepcion->getRelation('gasto') : null);

        return $recepcion;
    }

    /**
     * Versión reducida: sustitución del proveedor por un reclamo de material defectuoso recibido. Entra al inventario
     * (con su lote nuevo), cuenta como recibida en la línea, se carga al gasto como una recepción y, si ya no queda nada
     * pendiente ni defectuoso sin resolver, la orden queda recibida.
     */
    public function recibirSustitucion(User $actor, LineaOrdenCompra $linea, string $cantidad, ?string $lote, ?string $vence, string $referencia): void
    {
        $orden = OrdenCompra::query()->with(['lineas.material', 'movimientosPresupuesto'])->lockForUpdate()->findOrFail($linea->orden_compra_id);
        $linea = $orden->lineas->firstWhere('id', $linea->id);
        // La sustitución se documenta en el reclamo (sin recepción nueva).
        if ($linea->material !== null) {
            $mismaMoneda = (int) $linea->material->moneda_id === (int) $orden->moneda_id;
            $this->inventario->entrada($actor, $linea->material, ['cantidad' => $cantidad,
                'costo_unitario' => $mismaMoneda ? (string) Cantidades::costo($linea->precio_unitario) : null,
                'referencia' => "{$orden->codigo} · {$referencia}", 'token_envio' => (string) Str::uuid()]
                + ($linea->material->controla_lotes ? ['lote' => $lote, 'vence' => $vence] : []));
        }
        $linea->forceFill(['cantidad_recibida' => Cantidades::sumar($linea->cantidad_recibida, $cantidad),
            'cantidad_sustituida' => Cantidades::sumar($linea->cantidad_sustituida ?? '0', $cantidad)])->save();
        $compromiso = $orden->compromiso();
        if ($compromiso !== null) {
            $pendienteCompromiso = PresupuestoAnual::centavos($compromiso->monto)
                - $orden->movimientosPresupuesto->where('compromiso_origen_id', $compromiso->id)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
            $centavos = min(PresupuestoAnual::centavos((string) Dinero::importe($cantidad, (string) Cantidades::costo($linea->precio_unitario))), $pendienteCompromiso);
            if ($centavos > 0) {
                $this->movimiento($actor, $orden->presupuesto()->firstOrFail(), $orden, TipoMovimientoPresupuesto::Gasto, $centavos, $compromiso->id,
                    "Sustitución {$referencia} de {$orden->codigo}");
            }
        }
        $resuelta = $orden->lineas->every(fn (LineaOrdenCompra $l) => ! Cantidades::mayorQue($l->fresh()->pendiente(), 0)
            && ! Cantidades::mayorQue($l->fresh()->cantidad_defectuosa, $l->fresh()->cantidad_sustituida));
        if ($resuelta && $orden->estado === EstadoOrdenCompra::RecibidaParcial) {
            $orden->forceFill(['estado' => EstadoOrdenCompra::Recibida, 'version' => $orden->version + 1])->save();
        }
    }

    public function cerrar(User $actor, OrdenCompra $orden, ?string $motivo): OrdenCompra
    {
        return $this->finalizar($actor, $orden, 'cerrar', EstadoOrdenCompra::Cerrada,
            $this->motivo($motivo, 'motivo', 'Explica por qué se cierra sin recibir el resto (de 10 a 1000 caracteres).'));
    }

    public function anular(User $actor, OrdenCompra $orden, ?string $motivo): OrdenCompra
    {
        return $this->finalizar($actor, $orden, 'anular', EstadoOrdenCompra::Anulada,
            $this->motivo($motivo, 'motivo', 'Explica por qué se anula la orden (de 10 a 1000 caracteres).'));
    }

    /** Cierre por lo recibido o anulación: libera el saldo pendiente del compromiso; anular devuelve la solicitud a aprobada. */
    private function finalizar(User $actor, OrdenCompra $orden, string $permiso, EstadoOrdenCompra $estado, string $motivo): OrdenCompra
    {
        $resultado = DB::transaction(function () use ($actor, $orden, $permiso, $estado, $motivo) {
            $orden = OrdenCompra::query()->with('movimientosPresupuesto')->lockForUpdate()->findOrFail($orden->id);
            Gate::forUser($actor)->authorize($permiso, $orden);
            $antes = $orden->estado;
            $compromiso = $orden->compromiso();
            $liberacion = null;
            if ($compromiso !== null) {
                $pendiente = PresupuestoAnual::centavos($compromiso->monto)
                    - $orden->movimientosPresupuesto->where('compromiso_origen_id', $compromiso->id)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
                if ($pendiente > 0) {
                    $liberacion = $this->movimiento($actor, $orden->presupuesto()->firstOrFail(), $orden, TipoMovimientoPresupuesto::Liberacion,
                        $pendiente, $compromiso->id, ($estado === EstadoOrdenCompra::Anulada ? 'Anulación de ' : 'Cierre por lo recibido de ').$orden->codigo);
                }
            }
            $orden->forceFill(['estado' => $estado, 'finalizada_por_id' => $actor->id, 'finalizada_at' => now(),
                'motivo_finalizacion' => $motivo, 'version' => $orden->version + 1])->save();
            $this->auditoria->registrarCompra($estado === EstadoOrdenCompra::Anulada ? 'compra.orden_anulada' : 'compra.orden_cerrada', $orden, $actor,
                ['estado', 'motivo', 'movimiento'], array_filter([
                    'estado' => ['antes' => $antes->value, 'despues' => $estado->value],
                    'movimiento_id' => $liberacion ? ['antes' => null, 'despues' => $liberacion->id] : null,
                ]));
            if ($estado === EstadoOrdenCompra::Anulada) {
                $solicitud = SolicitudCompra::query()->lockForUpdate()->findOrFail($orden->solicitud_compra_id);
                $solicitud->forceFill(['estado' => EstadoSolicitudCompra::Aprobada, 'version' => $solicitud->version + 1])->save();
                $this->auditoria->registrarCompra('compra.reabierta', $solicitud, $actor, ['estado'], ['estado' => ['antes' => 'atendida', 'despues' => 'aprobada']]);
            }
            $orden->setRelation('liberacion', $liberacion);

            return $orden;
        });
        $this->avisoPresupuesto($resultado->relationLoaded('liberacion') ? $resultado->getRelation('liberacion') : null);

        return $resultado;
    }

    /**
     * D-33 (provisional, config/compras.php): desde el umbral, la orden se adjudica a una cotización y la solicitud debe
     * tener al menos el mínimo de cotizaciones vigentes en la moneda del presupuesto. Adjudicar una que no es la de menor
     * total exige un motivo. Devuelve ese motivo (o null).
     *
     * @param  array<string, mixed>  $datos
     */
    private function adjudicacion(SolicitudCompra $solicitud, ?CotizacionCompra $cotizacion, PresupuestoAnual $presupuesto, string $total, array $datos): ?string
    {
        $vigentes = CotizacionCompra::query()->where('solicitud_compra_id', $solicitud->id)->where('estado', EstadoCotizacion::Vigente)
            ->where('moneda_id', $presupuesto->moneda_id)->whereDate('validez', '>=', now(Zona::ZONA)->toDateString())->get(['id', 'total']);
        if ($cotizacion !== null && (int) $cotizacion->moneda_id !== (int) $presupuesto->moneda_id) {
            throw ValidationException::withMessages(['cotizacion_id' => 'La cotización está en otra moneda que el presupuesto anual: no se puede adjudicar.']);
        }
        $umbral = Dinero::monto((string) config('compras.umbral_cotizaciones')) ?? '0.01';
        $minimo = max(1, (int) config('compras.minimo_cotizaciones'));
        if (! BigDecimal::of($total)->isLessThan($umbral)) {
            $desde = PresupuestoAnual::formato(PresupuestoAnual::centavos($umbral), $presupuesto->moneda);
            if ($cotizacion === null) {
                throw ValidationException::withMessages(['cotizacion_id' => "Desde {$desde} la orden se adjudica a una de las cotizaciones registradas."]);
            }
            if ($vigentes->count() < $minimo) {
                throw ValidationException::withMessages(['cotizacion_id' => "Desde {$desde} se necesitan al menos {$minimo} cotizaciones vigentes; la solicitud tiene {$vigentes->count()}."]);
            }
        }
        if ($cotizacion === null) {
            return null;
        }
        $menor = $vigentes->contains(fn (CotizacionCompra $c) => BigDecimal::of((string) $c->total)->isLessThan((string) $cotizacion->total));

        return $menor ? $this->motivo(is_string($datos['motivo_adjudicacion'] ?? null) ? $datos['motivo_adjudicacion'] : null, 'motivo_adjudicacion',
            'No es la cotización de menor total: explica por qué se adjudica (de 10 a 1000 caracteres).') : null;
    }

    private function movimiento(User $actor, PresupuestoAnual $p, OrdenCompra $orden, TipoMovimientoPresupuesto $tipo, int $centavos,
        ?int $compromisoId, string $descripcion): MovimientoPresupuesto
    {
        $m = new MovimientoPresupuesto;
        $m->forceFill(['presupuesto_anual_id' => $p->id, 'area_id' => $orden->area_id, 'origen' => 'compra', 'orden_compra_id' => $orden->id,
            'tipo' => $tipo, 'descripcion' => mb_substr($descripcion, 0, 255), 'fecha' => now(Zona::ZONA)->toDateString(),
            'monto' => number_format($centavos / 100, 2, '.', ''), 'moneda_id' => $p->moneda_id, 'compromiso_origen_id' => $compromisoId,
            'registrado_por_id' => $actor->id])->save();
        $m->forceFill(['referencia' => sprintf('MP-%d-%06d', $p->anio, $m->id)])->save();

        return $m;
    }

    /** Después del commit: el aviso de presupuesto nunca anticipa un movimiento revertido ni bloquea el registro. */
    private function avisoPresupuesto(?MovimientoPresupuesto $movimiento): void
    {
        if ($movimiento === null) {
            return;
        }
        try {
            app(AvisosPresupuesto::class)->movimiento($movimiento);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function avisarSupervisores(SolicitudCompra $solicitud, User $actor): void
    {
        $destinatarios = User::query()->where('activo', true)->whereHas('areasSupervisadas', fn ($q) => $q->where('areas.id', $solicitud->area_id))
            ->whereIn('id', DB::table('proceso_usuario')->where('proceso_id', $solicitud->proceso_id)->where('activo', true)->select('user_id'))
            ->pluck('id');
        $this->avisos->despuesDelCommit('compra.solicitada', 'solicitud_compra', (int) $solicitud->id, 'enviada:'.$solicitud->version,
            $destinatarios, $actor, "Solicitud de compra {$solicitud->codigo}", mb_substr($solicitud->justificacion, 0, 300));
    }

    /**
     * Trabajo que origina la compra (opcional): un ticket o un mantenimiento que el actor puede ver, del mismo proceso.
     *
     * @param  array<string, mixed>  $datos  origen_tipo (ticket|mantenimiento), origen_id
     * @return array{ticket_id: ?int, mantenimiento_id: ?int}|null
     */
    private function origen(User $actor, array $datos, int $procesoId): ?array
    {
        $tipo = $datos['origen_tipo'] ?? null;
        $id = $this->id($datos['origen_id'] ?? null);
        if ($tipo === null || $tipo === '' || $id === null) {
            return null;
        }
        [$modelo, $proceso] = match ($tipo) {
            'ticket' => [$t = Ticket::query()->with('activo:id,proceso_id')->find($id), $t?->activo?->proceso_id],
            'mantenimiento' => [$m = Mantenimiento::query()->with('activo:id,proceso_id')->find($id), $m?->activo?->proceso_id],
            default => [null, null],
        };
        if ($modelo === null || (int) $proceso !== $procesoId || ! Gate::forUser($actor)->allows('view', $modelo)) {
            throw ValidationException::withMessages(['proceso_id' => 'El trabajo de origen no está disponible o no pertenece al proceso elegido.']);
        }

        return ['ticket_id' => $tipo === 'ticket' ? $modelo->id : null, 'mantenimiento_id' => $tipo === 'mantenimiento' ? $modelo->id : null];
    }

    /**
     * @return list<array{material_id: ?int, descripcion: string, unidad: string, cantidad: string}>
     */
    private function lineas(mixed $entrada, int $areaId, int $procesoId): array
    {
        $lineas = [];
        foreach (is_array($entrada) ? $entrada : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            $materialId = $this->id($fila['material_id'] ?? null);
            $descripcion = is_string($fila['descripcion'] ?? null) ? trim($fila['descripcion']) : '';
            $cantidadTexto = is_string($fila['cantidad'] ?? null) || is_int($fila['cantidad'] ?? null) ? trim((string) $fila['cantidad']) : '';
            if ($materialId === null && $descripcion === '' && $cantidadTexto === '') {
                continue;
            }
            $n = count($lineas) + 1;
            $cantidad = Dinero::cantidad($cantidadTexto)
                ?? throw ValidationException::withMessages(['lineas' => "Línea {$n}: indica una cantidad mayor que cero, con hasta 3 decimales."]);
            if ($materialId !== null) {
                $material = Material::query()->whereKey($materialId)->utilizablesEn($areaId, $procesoId)->first()
                    ?? throw ValidationException::withMessages(['lineas' => "Línea {$n}: el material no está activo en el área y proceso de la solicitud."]);
                $lineas[] = ['material_id' => $material->id, 'descripcion' => mb_substr($descripcion !== '' ? $descripcion : $material->nombre, 0, 200),
                    'unidad' => $material->unidad, 'cantidad' => $cantidad];

                continue;
            }
            $unidad = is_string($fila['unidad'] ?? null) ? trim($fila['unidad']) : '';
            if (mb_strlen($descripcion) < 3 || mb_strlen($descripcion) > 200) {
                throw ValidationException::withMessages(['lineas' => "Línea {$n}: describe el bien o servicio (de 3 a 200 caracteres) o elige un material."]);
            }
            if (! preg_match(GuardarMaterial::PATRON_UNIDAD, $unidad)) {
                throw ValidationException::withMessages(['lineas' => "Línea {$n}: indica la unidad (por ejemplo, «unidades», «servicio» o «metros»)."]);
            }
            $lineas[] = ['material_id' => null, 'descripcion' => $descripcion, 'unidad' => $unidad, 'cantidad' => $cantidad];
        }
        if ($lineas === []) {
            throw ValidationException::withMessages(['lineas' => 'Agrega al menos una línea con lo que se necesita comprar.']);
        }
        if (count($lineas) > self::MAX_LINEAS) {
            throw ValidationException::withMessages(['lineas' => 'Una solicitud admite hasta '.self::MAX_LINEAS.' líneas.']);
        }

        return $lineas;
    }

    /** @param  list<array{material_id: ?int, descripcion: string, unidad: string, cantidad: string}>  $lineas */
    private function guardarLineas(SolicitudCompra $solicitud, array $lineas): void
    {
        foreach ($lineas as $i => $linea) {
            (new LineaSolicitudCompra)->forceFill($linea + ['solicitud_compra_id' => $solicitud->id, 'orden' => $i + 1])->save();
        }
    }

    /** @param  array<string, mixed>  $datos */
    private function justificacion(array $datos): string
    {
        $texto = is_string($datos['justificacion'] ?? null) ? trim($datos['justificacion']) : '';
        if (mb_strlen($texto) < 10 || mb_strlen($texto) > 2000) {
            throw ValidationException::withMessages(['justificacion' => 'Explica para qué se necesita la compra (de 10 a 2000 caracteres).']);
        }

        return $texto;
    }

    private function motivo(?string $motivo, string $campo, string $mensaje): string
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }

        return $motivo;
    }

    /** @param  array<string, mixed>  $datos */
    private function version(SolicitudCompra $solicitud, array $datos): void
    {
        if ((string) ($datos['version'] ?? '') !== (string) $solicitud->version) {
            throw ValidationException::withMessages(['version' => 'La solicitud cambió mientras la editabas. Revisa su estado actual.']);
        }
    }

    /** @param  array<string, mixed>  $datos */
    private function token(array $datos): string
    {
        return is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
    }

    private function tokenUsado(): never
    {
        throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    private function conToken(callable $accion): mixed
    {
        try {
            return $accion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        }
    }

    private function id(mixed $valor): ?int
    {
        return is_int($valor) || (is_string($valor) && ctype_digit($valor) && $valor !== '') ? (int) $valor : null;
    }
}
