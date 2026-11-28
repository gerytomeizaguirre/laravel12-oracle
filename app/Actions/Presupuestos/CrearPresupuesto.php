<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.1 (RF-079): crea el presupuesto único de una orden con su versión 1 en borrador (sin partidas). Un reenvío
 * idéntico (mismo token y contenido) devuelve el ya creado; el mismo token con otro contenido se rechaza. La
 * unicidad por orden en la base resuelve dos altas simultáneas.
 */
class CrearPresupuesto
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    /** @param  array{moneda_id: int, justificacion: ?string, token_envio: string}  $datos */
    public function ejecutar(User $actor, Operacion $operacion, array $datos): Presupuesto
    {
        $huella = hash('sha256', json_encode([(int) $operacion->getKey(), (int) $datos['moneda_id'], $datos['justificacion']], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $operacion, $datos, $huella) {
                $operacion = $this->bloquear->orden($actor, $operacion);

                // E2.3A: sin FOR UPDATE sobre filas inexistentes (token nuevo, orden sin presupuesto): en InnoDB bloqueaba el
                // hueco de los índices únicos y dos órdenes independientes se interbloqueaban al insertar. La instantánea
                // nace después de bloquear la orden, que serializa los envíos de la misma orden; cualquier otra carrera
                // la deciden los índices UNIQUE (token y operacion_id) en el catch inferior. Una fila existente se bloquea
                // por su clave primaria, como antes.
                $previo = Presupuesto::query()->where('token_envio', $datos['token_envio'])->first();
                if ($previo !== null) {
                    $previo = Presupuesto::query()->lockForUpdate()->find($previo->id);
                    if (! $this->mismoEnvio($previo, $actor, $operacion, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado con otros datos. Actualiza la página.']);
                    }

                    return $previo;
                }
                if (Presupuesto::query()->where('operacion_id', $operacion->id)->exists()) {
                    throw ValidationException::withMessages(['presupuesto' => 'La orden ya tiene presupuesto: revisa o versiona el existente.']);
                }

                $moneda = Moneda::query()->lockForUpdate()->find($datos['moneda_id']);
                if ($moneda === null || ! $moneda->activo) {
                    throw ValidationException::withMessages(['moneda_id' => 'Selecciona una moneda activa del catálogo.']);
                }

                $presupuesto = (new Presupuesto)->forceFill([
                    'operacion_id' => $operacion->id, 'moneda_id' => $moneda->id, 'token_envio' => $datos['token_envio'],
                    'huella_envio' => $huella, 'creado_por_id' => $actor->id,
                ]);
                $presupuesto->save();
                $version = $presupuesto->versiones()->forceCreate([
                    'numero' => 1, 'estado' => EstadoVersionPresupuesto::Borrador, 'total_estimado' => '0.00',
                    'justificacion' => $datos['justificacion'], 'creada_por_id' => $actor->id,
                ]);

                $this->auditoria->registrarPresupuesto('presupuesto.creado', $presupuesto, $actor, ['moneda_id', 'justificacion', 'version'], [
                    'operacion_id' => $operacion->id, 'moneda_id' => $moneda->id, 'version_id' => $version->id, 'version_numero' => 1,
                    'version_estado' => EstadoVersionPresupuesto::Borrador->value,
                ]);

                return $presupuesto;
            });
        } catch (UniqueConstraintViolationException) {
            // Transacción ya revertida: lectura nueva (no la instantánea anterior) para distinguir qué índice decidió.
            // Nunca se devuelve una fila ajena: solo el mismo actor, orden y contenido cuentan como reenvío.
            $previo = Presupuesto::query()->where('token_envio', $datos['token_envio'])->first();
            if ($previo !== null) {
                if ($this->mismoEnvio($previo, $actor, $operacion, $huella)) {
                    return $previo;
                }
                throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado con otros datos. Actualiza la página.']);
            }
            throw ValidationException::withMessages(['presupuesto' => 'Otra persona registró el presupuesto de esta orden al mismo tiempo. Actualiza la página.']);
        }
    }

    private function mismoEnvio(Presupuesto $previo, User $actor, Operacion $operacion, string $huella): bool
    {
        return (int) $previo->creado_por_id === $actor->id && (int) $previo->operacion_id === (int) $operacion->id && hash_equals($previo->huella_envio, $huella);
    }
}
