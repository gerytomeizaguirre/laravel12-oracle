<?php

namespace App\Actions\Inventario;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTraslado;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Area;
use App\Models\Material;
use App\Models\Operacion;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario, etapa 2: traslado de existencia a otra área (o a otro almacén de la misma área).
 *
 * - Enviar: el custodio del origen registra la salida (al costo promedio vigente; los lotes salen por FEFO) y el
 *   traslado queda en tránsito. Se avisa a los Supervisores del área de destino.
 * - Recibir: un custodio del área de destino, distinto de quien envió, elige el material de destino (misma unidad,
 *   moneda y control de lotes) y registra la entrada al costo del envío, con los mismos lotes.
 * - Cancelar (en tránsito): el custodio del origen devuelve la existencia al origen, también con sus lotes.
 */
class GestionTraslados
{
    public function __construct(private RegistrarMovimientoMaterial $inventario, private RegistrarAuditoria $auditoria,
        private NotificarEvento $avisos) {}

    /** @param  array<string, mixed>  $datos  area_destino_id, cantidad, motivo, token_envio */
    public function enviar(User $actor, Material $origen, array $datos): TrasladoMaterial
    {
        Gate::forUser($actor)->authorize('registrarMovimiento', $origen);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $cantidad = Dinero::cantidad($datos['cantidad'] ?? null)
            ?? throw ValidationException::withMessages(['cantidad' => 'Indica una cantidad mayor que cero, con punto decimal y hasta 3 decimales.']);
        $motivo = $this->motivo($datos['motivo'] ?? null, 'motivo', 'Explica el traslado (de 10 a 1000 caracteres).');
        $areaId = is_string($datos['area_destino_id'] ?? null) && ctype_digit($datos['area_destino_id']) ? (int) $datos['area_destino_id']
            : (is_int($datos['area_destino_id'] ?? null) ? $datos['area_destino_id'] : 0);

        try {
            $traslado = DB::transaction(function () use ($actor, $origen, $token, $cantidad, $motivo, $areaId) {
                $previo = TrasladoMaterial::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->enviado_por_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                $area = Area::query()->whereKey($areaId)->where('activo', true)->first()
                    ?? throw ValidationException::withMessages(['area_destino_id' => 'Selecciona un área de destino activa.']);
                $traslado = (new TrasladoMaterial)->forceFill([
                    'material_origen_id' => $origen->id, 'area_destino_id' => $area->id, 'cantidad' => $cantidad,
                    'estado' => EstadoTraslado::EnTransito, 'motivo' => $motivo, 'enviado_por_id' => $actor->id, 'version' => 1, 'token_envio' => $token,
                ]);
                $traslado->save();
                $traslado->forceFill(['codigo' => sprintf('TR-%d-%06d', now(Operacion::ZONA)->year, $traslado->id)])->save();
                $salida = $this->inventario->trasladoSalida($actor, $origen, $traslado, $cantidad);
                $traslado->forceFill(['costo_unitario' => $salida->costo_unitario])->save();
                $this->auditoria->registrarInventario('traslado.enviado', $traslado, $actor,
                    ['codigo', 'material_origen_id', 'area_destino_id', 'cantidad', 'estado', 'motivo', 'movimiento'], [
                        'codigo' => ['antes' => null, 'despues' => $traslado->codigo], 'material_origen_id' => ['antes' => null, 'despues' => $origen->id],
                        'area_destino_id' => ['antes' => null, 'despues' => $area->id], 'cantidad' => ['antes' => null, 'despues' => $cantidad],
                        'estado' => ['antes' => null, 'despues' => 'en_transito'], 'movimiento_id' => ['antes' => null, 'despues' => $salida->id],
                    ]);
                $material = Material::query()->find($origen->id);
                $this->avisos->despuesDelCommit('traslado.enviado', 'traslado_material', (int) $traslado->id, 'enviado',
                    $area->supervisores()->where('users.activo', true)->where('users.id', '!=', $actor->id)->pluck('users.id'), $actor,
                    "Traslado {$traslado->codigo} por recibir", "{$material->nombre}: {$material->cantidadConUnidad($cantidad)} desde {$material->codigo}.");

                return $traslado;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        }

        return $traslado;
    }

    public function recibir(User $actor, TrasladoMaterial $traslado, mixed $materialDestinoId): TrasladoMaterial
    {
        $destinoId = is_string($materialDestinoId) && ctype_digit($materialDestinoId) ? (int) $materialDestinoId : (is_int($materialDestinoId) ? $materialDestinoId : 0);

        return DB::transaction(function () use ($actor, $traslado, $destinoId) {
            $traslado = TrasladoMaterial::query()->with('origen')->lockForUpdate()->findOrFail($traslado->id);
            if ($traslado->estado === EstadoTraslado::Recibido && (int) $traslado->recibido_por_id === $actor->id && (int) $traslado->material_destino_id === $destinoId) {
                return $traslado;
            }
            Gate::forUser($actor)->authorize('recibir', $traslado);
            $destino = Material::query()->whereKey($destinoId)->where('area_id', $traslado->area_destino_id)->where('activo', true)->first();
            if ($destino === null || (int) $destino->id === (int) $traslado->material_origen_id) {
                throw ValidationException::withMessages(['material_destino_id' => 'Selecciona un material activo del área de destino, distinto del de origen.']);
            }
            $this->compatibles($traslado->origen, $destino);
            $entrada = $this->inventario->trasladoEntrada($actor, $destino, $traslado, (string) Cantidades::de($traslado->cantidad),
                $traslado->costo_unitario === null ? null : (string) Cantidades::costo($traslado->costo_unitario), $this->lotesDeSalida($traslado, $destino));
            $traslado->forceFill(['estado' => EstadoTraslado::Recibido, 'material_destino_id' => $destino->id, 'recibido_por_id' => $actor->id,
                'recibido_at' => now(), 'version' => $traslado->version + 1])->save();
            $this->auditoria->registrarInventario('traslado.recibido', $traslado, $actor, ['material_destino_id', 'estado', 'movimiento'], [
                'material_destino_id' => ['antes' => null, 'despues' => $destino->id], 'estado' => ['antes' => 'en_transito', 'despues' => 'recibido'],
                'movimiento_id' => ['antes' => null, 'despues' => $entrada->id],
            ]);

            return $traslado;
        });
    }

    public function cancelar(User $actor, TrasladoMaterial $traslado, ?string $motivo): TrasladoMaterial
    {
        $motivo = $this->motivo($motivo, 'motivo_cancelacion', 'Explica por qué se cancela el traslado (de 10 a 1000 caracteres).');

        return DB::transaction(function () use ($actor, $traslado, $motivo) {
            $traslado = TrasladoMaterial::query()->with('origen')->lockForUpdate()->findOrFail($traslado->id);
            Gate::forUser($actor)->authorize('cancelar', $traslado);
            $entrada = $this->inventario->trasladoEntrada($actor, $traslado->origen, $traslado, (string) Cantidades::de($traslado->cantidad),
                $traslado->costo_unitario === null ? null : (string) Cantidades::costo($traslado->costo_unitario), $this->lotesDeSalida($traslado, $traslado->origen));
            $traslado->forceFill(['estado' => EstadoTraslado::Cancelado, 'cancelado_por_id' => $actor->id, 'cancelado_at' => now(),
                'motivo_cancelacion' => $motivo, 'version' => $traslado->version + 1])->save();
            $this->auditoria->registrarInventario('traslado.cancelado', $traslado, $actor, ['estado', 'motivo', 'movimiento'], [
                'estado' => ['antes' => 'en_transito', 'despues' => 'cancelado'], 'movimiento_id' => ['antes' => null, 'despues' => $entrada->id],
            ]);

            return $traslado;
        });
    }

    /** Misma unidad, misma moneda (el costo viaja con la existencia) y mismo control de lotes. */
    private function compatibles(Material $origen, Material $destino): void
    {
        if (mb_strtolower(trim($origen->unidad)) !== mb_strtolower(trim($destino->unidad))) {
            throw ValidationException::withMessages(['material_destino_id' => "El destino debe medirse en {$origen->unidad}, como el origen."]);
        }
        if ((int) $origen->moneda_id !== (int) $destino->moneda_id) {
            throw ValidationException::withMessages(['material_destino_id' => 'El destino se valora en otra moneda: no se puede trasladar el costo.']);
        }
        if ((bool) $origen->controla_lotes !== (bool) $destino->controla_lotes) {
            throw ValidationException::withMessages(['material_destino_id' => 'Origen y destino deben tener el mismo control de lotes.']);
        }
    }

    /** @return list<array{lote: string, vence: ?string, cantidad: string}>|null */
    private function lotesDeSalida(TrasladoMaterial $traslado, Material $material): ?array
    {
        if (! $material->controla_lotes) {
            return null;
        }
        $salida = $traslado->movimientos()->where('tipo', TipoMovimientoMaterial::TrasladoSalida->value)->firstOrFail();

        return DB::table('movimiento_lote')->join('lotes_material', 'lotes_material.id', '=', 'movimiento_lote.lote_material_id')
            ->where('movimiento_lote.movimiento_material_id', $salida->id)->orderBy('movimiento_lote.id')
            ->get(['lotes_material.lote', 'lotes_material.vence', 'movimiento_lote.cantidad'])
            ->map(fn ($f) => ['lote' => $f->lote, 'vence' => $f->vence === null ? null : substr((string) $f->vence, 0, 10), 'cantidad' => (string) Cantidades::de($f->cantidad)])
            ->all();
    }

    private function motivo(mixed $motivo, string $campo, string $mensaje): string
    {
        $motivo = is_string($motivo) ? trim($motivo) : '';
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }

        return $motivo;
    }
}
