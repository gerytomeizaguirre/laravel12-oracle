<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\CategoriaPresupuestaria;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.1: añade o edita una partida de la versión en borrador. El importe y el total se calculan en el servidor
 * (Dinero); cualquier importe o total enviado por el navegador se ignora. Añadir con el mismo token y contenido
 * devuelve la partida ya creada; el mismo token con otro contenido se rechaza.
 */
class GuardarPartida
{
    public const MAXIMO_PARTIDAS = 200;

    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    /** @param  array{categoria_presupuestaria_id: int, concepto: string, cantidad: string, unidad: ?string, precio_unitario: string, token_envio?: ?string}  $datos */
    public function ejecutar(User $actor, Operacion $operacion, int $versionId, array $datos, ?int $partidaId = null): PartidaPresupuesto
    {
        $cantidad = Dinero::cantidad($datos['cantidad']);
        $precio = Dinero::precio($datos['precio_unitario']);
        $errores = array_filter([
            'cantidad' => $cantidad === null ? 'Indica una cantidad mayor que cero, con hasta 9 enteros y 3 decimales (usa punto decimal).' : null,
            'precio_unitario' => $precio === null ? 'Indica un precio unitario de cero o más, con hasta 11 enteros y 4 decimales (usa punto decimal).' : null,
        ]);
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
        $importe = Dinero::importe($cantidad, $precio);
        if (Dinero::excedeMaximo($importe)) {
            throw ValidationException::withMessages(['precio_unitario' => 'El importe de la partida supera el máximo admitido ('.Dinero::formatear(Dinero::MAXIMO).').']);
        }
        $valores = [
            'categoria_presupuestaria_id' => (int) $datos['categoria_presupuestaria_id'],
            'concepto' => trim($datos['concepto']),
            'cantidad' => $cantidad,
            'unidad' => ($u = trim((string) ($datos['unidad'] ?? ''))) === '' ? null : $u,
            'precio_unitario' => $precio,
            'importe' => $importe,
        ];

        try {
            return DB::transaction(function () use ($actor, $operacion, $versionId, $datos, $partidaId, $valores) {
                $operacion = $this->bloquear->orden($actor, $operacion);
                $presupuesto = $this->bloquear->presupuesto($operacion);
                $version = $this->bloquear->version($presupuesto, $versionId);

                $token = $datos['token_envio'] ?? null;
                if ($partidaId === null && $token !== null) {
                    // E2.3A: sin FOR UPDATE sobre un token inexistente (bloqueo de hueco que interbloqueaba partidas de
                    // órdenes distintas al insertar). La orden bloqueada serializa los reenvíos de la misma versión y la
                    // instantánea nace después de ese bloqueo; otras carreras las decide el índice UNIQUE (catch inferior).
                    $previa = PartidaPresupuesto::query()->where('token_envio', $token)->first();
                    $previa = $previa === null ? null : PartidaPresupuesto::query()->lockForUpdate()->find($previa->id);
                    if ($previa !== null) {
                        if ((int) $previa->version_presupuesto_id !== (int) $version->id || ! $this->mismoContenido($previa, $valores)) {
                            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado con otros datos. Actualiza la página.']);
                        }

                        return $previa;
                    }
                }
                $this->bloquear->exigirBorrador($version);

                $partida = null;
                if ($partidaId !== null) {
                    $partida = PartidaPresupuesto::query()->whereKey($partidaId)->where('version_presupuesto_id', $version->id)->lockForUpdate()->firstOrFail();
                } elseif ($version->partidas()->count() >= self::MAXIMO_PARTIDAS) {
                    throw ValidationException::withMessages(['partida' => 'Una versión admite como máximo '.self::MAXIMO_PARTIDAS.' partidas.']);
                }

                // Una categoría desactivada se conserva en partidas existentes que no cambian de categoría.
                $categoria = CategoriaPresupuestaria::query()->lockForUpdate()->find($valores['categoria_presupuestaria_id']);
                $conserva = $partida !== null && (int) $partida->categoria_presupuestaria_id === $valores['categoria_presupuestaria_id'];
                if ($categoria === null || (! $categoria->activo && ! $conserva)) {
                    throw ValidationException::withMessages(['categoria_presupuestaria_id' => 'Selecciona una categoría presupuestaria activa.']);
                }

                $anterior = $partida?->only(array_keys($valores));
                if ($partida === null) {
                    $partida = (new PartidaPresupuesto)->forceFill($valores + [
                        'version_presupuesto_id' => $version->id,
                        'orden' => ((int) $version->partidas()->max('orden')) + 1,
                        'token_envio' => $token,
                    ]);
                    $partida->save();
                    $accion = 'presupuesto.partida_agregada';
                    $campos = ['partida', ...array_keys($valores)];
                } else {
                    $partida->forceFill($valores);
                    $campos = array_keys(array_filter($valores, fn ($v, $k) => ! $this->igual($anterior[$k] ?? null, $v, $k), ARRAY_FILTER_USE_BOTH));
                    if ($campos === []) {
                        return $partida;
                    }
                    $partida->save();
                    $accion = 'presupuesto.partida_editada';
                }
                $total = $this->bloquear->recalcular($version);

                $this->auditoria->registrarPresupuesto($accion, $presupuesto, $actor, $campos, [
                    'version_id' => $version->id, 'version_numero' => $version->numero, 'partida_id' => $partida->id,
                    'categoria_presupuestaria_id' => $valores['categoria_presupuestaria_id'], 'cantidad' => $valores['cantidad'],
                    'precio_unitario' => $valores['precio_unitario'], 'importe' => $valores['importe'], 'total_estimado' => $total,
                ]);

                return $partida;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue enviado. Actualiza la página.']);
        }
    }

    private function mismoContenido(PartidaPresupuesto $previa, array $valores): bool
    {
        foreach ($valores as $campo => $valor) {
            if (! $this->igual($previa->getAttribute($campo), $valor, $campo)) {
                return false;
            }
        }

        return true;
    }

    private function igual(mixed $antes, mixed $despues, string $campo): bool
    {
        return match ($campo) {
            'cantidad' => Dinero::normalizar($antes, 3)->isEqualTo(Dinero::normalizar($despues, 3)),
            'precio_unitario' => Dinero::normalizar($antes, 4)->isEqualTo(Dinero::normalizar($despues, 4)),
            'importe' => Dinero::iguales($antes, $despues),
            'categoria_presupuestaria_id' => (int) $antes === (int) $despues,
            default => $antes === $despues,
        };
    }
}
