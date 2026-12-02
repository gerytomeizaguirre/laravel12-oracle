<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * B-31, opción B (paso administrativo): el Administrador asigna el área y el proceso de un proveedor histórico sin
 * alcance completo. Solo escribe area_id y proceso_id (más la versión N+1 con su instantánea y la bitácora con antes y
 * después). No fija el tipo, no homologa, no toca documentos, contratos ni versiones anteriores y no concede facultades
 * contractuales. El tipo lo completa después el Gestor contractual del alcance con el mecanismo versionado vigente
 * (GestionProveedores::actualizar), que deja sin efecto la homologación de la versión anterior.
 *
 * - Un valor ya registrado (área o proceso) se conserva: el acto solo completa lo que falta.
 * - Un proveedor ya regularizado no admite el acto; reenviar exactamente el mismo alcance es idempotente (sin cambios).
 * - Concurrencia: fila bloqueada, revalidación de la elegibilidad y de la versión leída dentro de la transacción.
 */
class RegularizarAlcanceProveedor
{
    public function __construct(private GestionProveedores $proveedores) {}

    public function ejecutar(User $actor, Proveedor $proveedor, array $datos): Proveedor
    {
        // Sin la facultad administrativa no hay acto (Supervisor, Operador, Auditor o cuenta inactiva): 403.
        if (! $actor->tienePermiso('proveedores.regularizar')) {
            Gate::forUser($actor)->authorize('regularizarAlcance', $proveedor);
        }

        return DB::transaction(function () use ($actor, $proveedor, $datos) {
            $actual = Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->firstOrFail();
            $areaId = (int) $datos['area_id'];
            $procesoId = (int) $datos['proceso_id'];

            // Solicitud repetida (doble envío o carrera con el mismo alcance): sin versión ni evento nuevos.
            if (! $actual->pendienteDeAlcance() && (int) $actual->area_id === $areaId && (int) $actual->proceso_id === $procesoId) {
                return $actual;
            }
            // Ya regularizado con otro alcance: el acto no es un mecanismo de reasignación (403).
            Gate::forUser($actor)->authorize('regularizarAlcance', $actual);

            if ((int) $actual->version !== (int) $datos['version']) {
                throw ValidationException::withMessages(['version' => 'El proveedor cambió desde que abriste el formulario. Vuelve a abrir la regularización.']);
            }
            // Lo ya registrado se conserva: el acto no reasigna libremente el alcance.
            if ($actual->area_id !== null && (int) $actual->area_id !== $areaId) {
                throw ValidationException::withMessages(['area_id' => 'El proveedor ya tiene un área registrada; la regularización solo completa el dato que falta.']);
            }
            if ($actual->proceso_id !== null && (int) $actual->proceso_id !== $procesoId) {
                throw ValidationException::withMessages(['proceso_id' => 'El proveedor ya tiene un proceso registrado; la regularización solo completa el dato que falta.']);
            }

            $area = Area::query()->whereKey($areaId)->lockForUpdate()->first();
            if ($area === null || ! $area->activo) {
                throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']);
            }
            $proceso = Proceso::query()->whereKey($procesoId)->lockForUpdate()->first();
            // Mismo mensaje para un proceso inexistente, inactivo o de otra área: no revela registros ajenos.
            if ($proceso === null || ! $proceso->activo || (int) $proceso->area_id !== $areaId) {
                throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo que pertenezca al área elegida.']);
            }

            $antes = ['area_id' => $actual->area_id === null ? null : (int) $actual->area_id,
                'proceso_id' => $actual->proceso_id === null ? null : (int) $actual->proceso_id];
            $actual->forceFill(['area_id' => $areaId, 'proceso_id' => $procesoId, 'version' => $actual->version + 1])->save();
            $this->proveedores->version($actual, $actor, $datos['motivo']);
            $campos = array_keys(array_filter(['area_id' => $antes['area_id'] !== $areaId, 'proceso_id' => $antes['proceso_id'] !== $procesoId]));
            app(RegistrarAuditoria::class)->registrarProveedor('proveedor.alcance_regularizado', $actual, $actor, $campos, [
                'area_id' => ['antes' => $antes['area_id'], 'despues' => $areaId],
                'proceso_id' => ['antes' => $antes['proceso_id'], 'despues' => $procesoId],
                'version' => ['antes' => $actual->version - 1, 'despues' => $actual->version],
            ]);

            return $actual;
        });
    }
}
