<?php

namespace App\Actions\Inventario;

use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoSolicitudMaterial;
use App\Enums\Rol;
use App\Models\EventoMantenimiento;
use App\Models\LineaSolicitudMaterial;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Solicitudes de materiales (versión reducida): el operador las pide desde su tarea; el Supervisor del mantenimiento
 * autoriza total o parcialmente (o rechaza) y entrega, lo que sale del inventario como consumo del mantenimiento
 * (lotes FEFO disponibles); el operador registra lo consumido y devuelve el sobrante, que vuelve a sus lotes.
 */
class GestionSolicitudesMaterial
{
    public function __construct(private RegistrarMovimientoMaterial $inventario, private RegistrarEnvioUnico $envios) {}

    /** @param list<array{material_id: mixed, cantidad: mixed}> $lineas */
    public function solicitar(User $actor, TareaTrabajo $tarea, array $lineas, ?string $motivo, string $token): SolicitudMaterial
    {
        return $this->envios->ejecutar(SolicitudMaterial::class, $actor, $token, fn () => DB::transaction(function () use ($actor, $tarea, $lineas, $motivo, $token) {
            $tarea = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $mantenimiento = $tarea->mantenimiento_id ? Mantenimiento::query()->with('activo')->find($tarea->mantenimiento_id) : null;
            if ($actor->rolDefinido() !== Rol::Operador || ! $tarea->asignadaA($actor) || $mantenimiento === null) {
                throw ValidationException::withMessages(['solicitud' => 'Solo el operador de una tarea de mantenimiento pide materiales desde ella.']);
            }
            if (! $mantenimiento->estado->admiteAvance()) {
                throw ValidationException::withMessages(['solicitud' => 'El mantenimiento debe estar aprobado o en ejecución para pedir materiales.']);
            }
            $limpias = [];
            foreach ($lineas as $i => $linea) {
                $cantidad = Dinero::cantidad($linea['cantidad'] ?? null);
                if (($linea['material_id'] ?? '') === '' && ($linea['cantidad'] ?? '') === '') {
                    continue;
                }
                if ($cantidad === null || ! Cantidades::mayorQue($cantidad, 0)) {
                    throw ValidationException::withMessages(["lineas.{$i}.cantidad" => 'Indica una cantidad mayor que cero (hasta 3 decimales).']);
                }
                $material = Material::query()->whereKey((int) ($linea['material_id'] ?? 0))
                    ->utilizablesEn((int) $mantenimiento->areaId(), $mantenimiento->activo?->proceso_id === null ? null : (int) $mantenimiento->activo->proceso_id,
                        $mantenimiento->activo?->infraestructura_id === null ? null : (int) $mantenimiento->activo->infraestructura_id)->first();
                if (! $material || isset($limpias[$material->id])) {
                    throw ValidationException::withMessages(["lineas.{$i}.material_id" => 'Elige materiales distintos del inventario de este trabajo.']);
                }
                $limpias[$material->id] = $cantidad;
            }
            if ($limpias === []) {
                throw ValidationException::withMessages(['lineas' => 'Agrega al menos un material.']);
            }
            $solicitud = (new SolicitudMaterial)->forceFill(['tarea_trabajo_id' => $tarea->id, 'mantenimiento_id' => $mantenimiento->id,
                'solicitado_por_id' => $actor->id, 'estado' => EstadoSolicitudMaterial::Solicitada,
                'motivo' => $motivo !== null && trim($motivo) !== '' ? trim($motivo) : null, 'token_envio' => $token]);
            $solicitud->save();
            $solicitud->forceFill(['codigo' => sprintf('SMT-%06d', $solicitud->id)])->save();
            foreach ($limpias as $materialId => $cantidad) {
                (new LineaSolicitudMaterial)->forceFill(['solicitud_material_id' => $solicitud->id, 'material_id' => $materialId,
                    'cantidad_solicitada' => $cantidad])->save();
            }
            $this->evento($actor, $solicitud, 'materiales.solicitados', count($limpias).' material(es)');

            return $solicitud;
        }));
    }

    /**
     * El Supervisor autoriza cada línea por una cantidad entre cero y lo pedido. Todo en cero rechaza (con motivo).
     *
     * @param  array<int|string, mixed>  $autorizadas  linea_id => cantidad
     */
    public function decidir(User $actor, SolicitudMaterial $solicitud, array $autorizadas, ?string $motivoRechazo): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud, $autorizadas, $motivoRechazo) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Solicitada], 'Esta solicitud ya fue decidida.');
            Gate::forUser($actor)->authorize('decidir', $actual);
            $completa = true;
            $alguna = false;
            foreach ($actual->lineas()->lockForUpdate()->get() as $linea) {
                $valor = $autorizadas[$linea->id] ?? '0';
                $cantidad = $valor === '' || $valor === null ? '0.000' : (in_array(trim((string) $valor), ['0', '0.0', '0.00', '0.000'], true) ? '0.000' : Dinero::cantidad($valor));
                if ($cantidad === null || Cantidades::mayorQue($cantidad, $linea->cantidad_solicitada)) {
                    throw ValidationException::withMessages(["autorizadas.{$linea->id}" => 'Autoriza entre cero y lo solicitado.']);
                }
                $completa = $completa && ! Cantidades::mayorQue($linea->cantidad_solicitada, $cantidad);
                $alguna = $alguna || Cantidades::mayorQue($cantidad, 0);
                $linea->forceFill(['cantidad_autorizada' => $cantidad])->save();
            }
            $motivoRechazo = $motivoRechazo !== null && trim($motivoRechazo) !== '' ? trim($motivoRechazo) : null;
            if (! $alguna && $motivoRechazo === null) {
                throw ValidationException::withMessages(['motivo_rechazo' => 'Para rechazar la solicitud indica el motivo.']);
            }
            $estado = ! $alguna ? EstadoSolicitudMaterial::Rechazada : ($completa ? EstadoSolicitudMaterial::Autorizada : EstadoSolicitudMaterial::AutorizadaParcial);
            $actual->forceFill(['estado' => $estado, 'decidido_por_id' => $actor->id, 'decidido_at' => now(),
                'motivo_rechazo' => $estado === EstadoSolicitudMaterial::Rechazada ? $motivoRechazo : null])->save();
            $this->evento($actor, $actual, 'materiales.'.$estado->value, $estado === EstadoSolicitudMaterial::Rechazada ? $motivoRechazo : null);

            return $actual;
        });
    }

    /** Entrega lo autorizado: sale del inventario como consumo del mantenimiento. Sin existencia, nada se entrega. */
    public function entregar(User $actor, SolicitudMaterial $solicitud): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Autorizada, EstadoSolicitudMaterial::AutorizadaParcial], 'Solo se entrega una solicitud autorizada.');
            Gate::forUser($actor)->authorize('decidir', $actual);
            $mantenimiento = Mantenimiento::query()->findOrFail($actual->mantenimiento_id);
            foreach ($actual->lineas()->with('material')->lockForUpdate()->get() as $linea) {
                if (! Cantidades::mayorQue($linea->cantidad_autorizada, 0)) {
                    continue;
                }
                try {
                    $this->inventario->consumo($actor, $linea->material, $mantenimiento, ['cantidad' => (string) $linea->cantidad_autorizada,
                        'token_envio' => (string) Str::uuid(), 'referencia' => $actual->codigo]);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['entrega' => 'No hay existencia disponible de '.$linea->material->codigo
                        .' para entregar lo autorizado. Gestiona una compra o pide una transferencia. ('.collect($e->errors())->flatten()->first().')']);
                }
                $linea->forceFill(['cantidad_entregada' => $linea->cantidad_autorizada])->save();
            }
            $actual->forceFill(['estado' => EstadoSolicitudMaterial::Entregada, 'entregado_por_id' => $actor->id, 'entregado_at' => now()])->save();
            $this->evento($actor, $actual, 'materiales.entregados', null);

            return $actual;
        });
    }

    /**
     * El operador cierra la solicitud indicando, por línea, lo consumido y lo devuelto (que debe sumar lo entregado).
     * Lo devuelto vuelve al inventario y a sus lotes.
     *
     * @param  array<int|string, mixed>  $consumidas  linea_id => cantidad
     */
    public function registrarUso(User $actor, SolicitudMaterial $solicitud, array $consumidas): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud, $consumidas) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Entregada], 'Solo se registra el uso de una solicitud entregada.');
            Gate::forUser($actor)->authorize('registrarUso', $actual);
            $mantenimiento = Mantenimiento::query()->findOrFail($actual->mantenimiento_id);
            foreach ($actual->lineas()->with('material')->lockForUpdate()->get() as $linea) {
                if (! Cantidades::mayorQue($linea->cantidad_entregada, 0)) {
                    continue;
                }
                $valor = trim((string) ($consumidas[$linea->id] ?? ''));
                $consumida = preg_match('/^0(\.0{1,3})?$/', $valor) ? '0.000' : Dinero::cantidad($valor);
                if ($consumida === null || Cantidades::mayorQue($consumida, $linea->cantidad_entregada)) {
                    throw ValidationException::withMessages(["consumidas.{$linea->id}" => 'Indica lo consumido, entre cero y lo entregado.']);
                }
                $bloqueada = $this->entregadoDeLotesBloqueados($actual, $linea);
                if (Cantidades::mayorQue($consumida, Cantidades::restar($linea->cantidad_entregada, $bloqueada))) {
                    throw ValidationException::withMessages(["consumidas.{$linea->id}" => 'Se entregaron '.(float) $bloqueada.' de un lote bloqueado por defecto: '
                        .'no se registran como consumidos. Devuélvelos y pide otro lote.']);
                }
                $devuelta = Cantidades::restar($linea->cantidad_entregada, $consumida);
                if (Cantidades::mayorQue($devuelta, 0)) {
                    $this->inventario->devolucion($actor, $linea->material, $mantenimiento, ['cantidad' => $devuelta,
                        'token_envio' => (string) Str::uuid(), 'referencia' => $actual->codigo]);
                }
                $linea->forceFill(['cantidad_consumida' => $consumida, 'cantidad_devuelta' => $devuelta])->save();
            }
            $actual->forceFill(['estado' => EstadoSolicitudMaterial::Cerrada, 'cerrado_at' => now()])->save();
            $this->evento($actor, $actual, 'materiales.cerrados', null);

            return $actual;
        });
    }

    /** Cantidad entregada en esta solicitud desde lotes que hoy están bloqueados o defectuosos. */
    private function entregadoDeLotesBloqueados(SolicitudMaterial $solicitud, LineaSolicitudMaterial $linea): string
    {
        $total = DB::table('movimiento_lote')->join('movimientos_material', 'movimientos_material.id', '=', 'movimiento_lote.movimiento_material_id')
            ->join('lotes_material', 'lotes_material.id', '=', 'movimiento_lote.lote_material_id')
            ->where('movimientos_material.material_id', $linea->material_id)->where('movimientos_material.mantenimiento_id', $solicitud->mantenimiento_id)
            ->where('movimientos_material.referencia', $solicitud->codigo)->where('movimientos_material.tipo', 'consumo')
            ->where('lotes_material.estado', '!=', 'disponible')->sum('movimiento_lote.cantidad');

        return (string) Cantidades::de((string) $total);
    }

    /** @param list<EstadoSolicitudMaterial> $estados */
    private function bloquear(SolicitudMaterial $solicitud, array $estados, string $mensaje): SolicitudMaterial
    {
        // Mantenimiento antes que la solicitud (mismo orden que el resto de escrituras del mantenimiento).
        Mantenimiento::query()->whereKey($solicitud->mantenimiento_id)->lockForUpdate()->first();
        $actual = SolicitudMaterial::query()->lockForUpdate()->findOrFail($solicitud->id);
        if (! in_array($actual->estado, $estados, true)) {
            throw ValidationException::withMessages(['solicitud' => $mensaje]);
        }

        return $actual;
    }

    private function evento(User $actor, SolicitudMaterial $solicitud, string $accion, ?string $detalle): void
    {
        EventoMantenimiento::registrar($actor, $accion, $solicitud->codigo.($detalle ? ' — '.$detalle : ''),
            ['mantenimiento_id' => $solicitud->mantenimiento_id, 'tarea_trabajo_id' => $solicitud->tarea_trabajo_id]);
    }
}
