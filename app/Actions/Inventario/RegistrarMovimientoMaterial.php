<?php

namespace App\Actions\Inventario;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Actividad;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario de consumo: único punto que cambia la existencia de un material. Cada movimiento bloquea la fila del
 * material, valida el saldo, guarda el movimiento inmutable con la existencia y el costo promedio resultantes, actualiza
 * el material y audita, todo en una transacción. `token_envio` hace idempotente el reenvío del mismo formulario.
 *
 * - Entrada y ajustes: quien custodia el material (MaterialPolicy::registrarMovimiento). La entrada valorada recalcula
 *   el costo promedio ponderado (D-30); sin costo se valora al promedio vigente. El ajuste exige motivo.
 * - Consumo y devolución: se autorizan con la política del contexto (ActividadPolicy::agregarSeguimiento o
 *   MantenimientoPolicy::ejecutar), con el contexto abierto y el material activo del área (y del proceso, si lo tiene)
 *   del trabajo. La devolución no supera lo consumido menos lo ya devuelto en ese mismo contexto.
 * - Al llegar al punto de reorden se avisa a los Supervisores del área custodia, después del commit.
 */
class RegistrarMovimientoMaterial
{
    public function __construct(private RegistrarAuditoria $auditoria, private NotificarEvento $avisos) {}

    /** @param  array<string, mixed>  $datos  cantidad, costo_unitario (opcional), referencia, token_envio */
    public function entrada(User $actor, Material $material, array $datos): MovimientoMaterial
    {
        $costo = $this->costo($datos['costo_unitario'] ?? null);

        return $this->registrar($actor, $material, TipoMovimientoMaterial::Entrada, $datos, costo: $costo);
    }

    /** @param  array<string, mixed>  $datos  sentido (suma|resta), cantidad, motivo, token_envio */
    public function ajuste(User $actor, Material $material, array $datos): MovimientoMaterial
    {
        $tipo = match ($datos['sentido'] ?? null) {
            'suma' => TipoMovimientoMaterial::AjusteEntrada,
            'resta' => TipoMovimientoMaterial::AjusteSalida,
            default => throw ValidationException::withMessages(['sentido' => 'Indica si el ajuste suma o resta existencia.']),
        };
        $motivo = is_string($datos['motivo'] ?? null) ? trim($datos['motivo']) : '';
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Explica el motivo del ajuste (de 10 a 1000 caracteres): conteo físico, merma, rotura…']);
        }

        return $this->registrar($actor, $material, $tipo, $datos, motivo: $motivo);
    }

    /** @param  array<string, mixed>  $datos  cantidad, token_envio */
    public function consumo(User $actor, Material $material, Actividad|Mantenimiento $contexto, array $datos): MovimientoMaterial
    {
        return $this->registrar($actor, $material, TipoMovimientoMaterial::Consumo, $datos, contexto: $contexto);
    }

    /** @param  array<string, mixed>  $datos  cantidad, token_envio */
    public function devolucion(User $actor, Material $material, Actividad|Mantenimiento $contexto, array $datos): MovimientoMaterial
    {
        return $this->registrar($actor, $material, TipoMovimientoMaterial::Devolucion, $datos, contexto: $contexto);
    }

    /** Cantidad neta usada (consumo − devolución) de un material en un contexto. */
    public static function netoEnContexto(int $materialId, Actividad|Mantenimiento $contexto): string
    {
        $columna = $contexto instanceof Actividad ? 'actividad_id' : 'mantenimiento_id';
        $filas = MovimientoMaterial::query()->where('material_id', $materialId)->where($columna, $contexto->getKey())
            ->whereIn('tipo', [TipoMovimientoMaterial::Consumo->value, TipoMovimientoMaterial::Devolucion->value])
            ->get(['tipo', 'cantidad']);
        $neto = '0.000';
        foreach ($filas as $fila) {
            $neto = $fila->tipo === TipoMovimientoMaterial::Consumo ? Cantidades::sumar($neto, $fila->cantidad) : Cantidades::restar($neto, $fila->cantidad);
        }

        return $neto;
    }

    /** @param  array<string, mixed>  $datos */
    private function registrar(User $actor, Material $material, TipoMovimientoMaterial $tipo, array $datos,
        ?string $costo = null, ?string $motivo = null, Actividad|Mantenimiento|null $contexto = null): MovimientoMaterial
    {
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $cantidad = Dinero::cantidad($datos['cantidad'] ?? null)
            ?? throw ValidationException::withMessages(['cantidad' => 'Indica una cantidad mayor que cero, con punto decimal y hasta 3 decimales.']);
        $referencia = is_string($datos['referencia'] ?? null) && trim($datos['referencia']) !== '' ? trim($datos['referencia']) : null;
        if ($referencia !== null && mb_strlen($referencia) > 100) {
            throw ValidationException::withMessages(['referencia' => 'La referencia admite hasta 100 caracteres.']);
        }

        try {
            return DB::transaction(function () use ($actor, $material, $tipo, $token, $cantidad, $costo, $motivo, $referencia, $contexto) {
                $previo = MovimientoMaterial::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->actor_id === $actor->id && (int) $previo->material_id === (int) $material->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                $material = Material::query()->lockForUpdate()->findOrFail($material->id);
                if ($contexto === null) {
                    Gate::forUser($actor)->authorize('registrarMovimiento', $material);
                    // B-23: quien no ve costos (Administrador, Operador) no los introduce; su entrada se valora al promedio.
                    if ($costo !== null && ! $actor->can('verCostos', $material)) {
                        throw ValidationException::withMessages(['costo_unitario' => 'No tienes acceso a los costos del inventario: registra la entrada sin costo.']);
                    }
                } else {
                    $contexto = $this->validarContexto($actor, $material, $contexto);
                }
                if (! $material->activo) {
                    throw ValidationException::withMessages(['cantidad' => 'El material está inactivo y no admite movimientos.']);
                }

                $existencia = (string) Cantidades::de($material->existencia);
                if ($tipo->suma()) {
                    $resultante = Cantidades::sumar($existencia, $cantidad);
                    if (Cantidades::mayorQue($resultante, Cantidades::MAXIMA)) {
                        throw ValidationException::withMessages(['cantidad' => 'La existencia resultante supera el máximo admitido.']);
                    }
                } else {
                    if (Cantidades::mayorQue($cantidad, $existencia)) {
                        throw ValidationException::withMessages(['cantidad' => 'No hay existencia suficiente: quedan '.$material->cantidadConUnidad($existencia).'.']);
                    }
                    $resultante = Cantidades::restar($existencia, $cantidad);
                }
                if ($tipo === TipoMovimientoMaterial::Devolucion && Cantidades::mayorQue($cantidad, self::netoEnContexto((int) $material->id, $contexto))) {
                    throw ValidationException::withMessages(['cantidad' => 'Solo puedes devolver lo consumido en este trabajo que aún no se devolvió ('
                        .$material->cantidadConUnidad(self::netoEnContexto((int) $material->id, $contexto)).').']);
                }

                $promedioAnterior = $material->costo_promedio === null ? null : (string) Cantidades::costo($material->costo_promedio);
                $promedio = $tipo === TipoMovimientoMaterial::Entrada && $costo !== null
                    ? Cantidades::promedio($existencia, $promedioAnterior, $cantidad, $costo) : $promedioAnterior;
                $costoMovimiento = $costo ?? $promedioAnterior;

                $movimiento = (new MovimientoMaterial)->forceFill([
                    'material_id' => $material->id, 'tipo' => $tipo, 'cantidad' => $cantidad, 'existencia_resultante' => $resultante,
                    'costo_unitario' => $costoMovimiento, 'costo_promedio_resultante' => $promedio,
                    'actividad_id' => $contexto instanceof Actividad ? $contexto->id : null,
                    'mantenimiento_id' => $contexto instanceof Mantenimiento ? $contexto->id : null,
                    'referencia' => $referencia, 'motivo' => $motivo, 'actor_id' => $actor->id, 'token_envio' => $token,
                ]);
                $movimiento->save();
                $estabaSobreReorden = $material->punto_reorden !== null && Cantidades::mayorQue($existencia, $material->punto_reorden);
                $material->forceFill(['existencia' => $resultante, 'costo_promedio' => $promedio])->save();

                $this->auditoria->registrarMaterial('material.movimiento', $material, $actor,
                    array_values(array_filter(['movimiento', 'tipo', 'cantidad', $costo !== null ? 'costo_unitario' : null,
                        $contexto instanceof Actividad ? 'actividad_id' : null, $contexto instanceof Mantenimiento ? 'mantenimiento_id' : null,
                        $referencia !== null ? 'referencia' : null, $motivo !== null ? 'motivo' : null])),
                    array_filter([
                        'movimiento_id' => ['antes' => null, 'despues' => $movimiento->id],
                        'tipo' => ['antes' => null, 'despues' => $tipo->value],
                        'cantidad' => ['antes' => null, 'despues' => $cantidad],
                        'existencia_resultante' => ['antes' => $existencia, 'despues' => $resultante],
                        'actividad_id' => $contexto instanceof Actividad ? ['antes' => null, 'despues' => $contexto->id] : null,
                        'mantenimiento_id' => $contexto instanceof Mantenimiento ? ['antes' => null, 'despues' => $contexto->id] : null,
                    ]));

                if ($estabaSobreReorden && $material->bajoReorden()) {
                    $this->avisos->despuesDelCommit('material.reorden', 'material', (int) $material->id, 'reorden:'.$movimiento->id,
                        $material->area?->supervisores()->where('users.activo', true)->pluck('users.id') ?? [], $actor,
                        "Reponer {$material->codigo}",
                        "{$material->nombre}: quedan {$material->cantidadConUnidad($resultante)} (punto de reorden {$material->cantidadConUnidad($material->punto_reorden)}).");
                }

                return $movimiento;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        }
    }

    /** Reautoriza el contexto con bloqueo y comprueba que el material le pertenece. */
    private function validarContexto(User $actor, Material $material, Actividad|Mantenimiento $contexto): Actividad|Mantenimiento
    {
        if ($contexto instanceof Actividad) {
            $contexto = Actividad::query()->with('operacion')->lockForUpdate()->findOrFail($contexto->id);
            Gate::forUser($actor)->authorize('agregarSeguimiento', $contexto);
            $areaId = (int) $contexto->operacion->area_id;
            $procesoId = $contexto->operacion->proceso_id === null ? null : (int) $contexto->operacion->proceso_id;
        } else {
            $contexto = Mantenimiento::query()->with('activo.proceso')->lockForUpdate()->findOrFail($contexto->id);
            Gate::forUser($actor)->authorize('ejecutar', $contexto);
            $areaId = (int) $contexto->areaId();
            $procesoId = $contexto->activo?->proceso_id === null ? null : (int) $contexto->activo->proceso_id;
        }
        $pertenece = Material::query()->whereKey($material->id)->utilizablesEn($areaId, $procesoId)->exists();
        if (! $pertenece) {
            throw ValidationException::withMessages(['material_id' => 'Selecciona un material activo del área (y del proceso) de este trabajo.']);
        }

        return $contexto;
    }

    private function costo(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }

        return Dinero::precio($valor) ?? throw ValidationException::withMessages(['costo_unitario' => 'Usa un costo unitario con punto decimal y hasta 4 decimales (por ejemplo, 125.50).']);
    }
}
