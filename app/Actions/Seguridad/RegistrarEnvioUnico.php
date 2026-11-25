<?php

namespace App\Actions\Seguridad;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * M5.2: alta idempotente por identificador de envío (`token_envio`, generado por el servidor al mostrar
 * el formulario). Un reenvío del mismo formulario devuelve el registro ya creado en lugar de duplicarlo;
 * ante dos solicitudes simultáneas, el índice único hace fallar la segunda, que devuelve la primera.
 *
 * El resultado indica si se creó ahora con `wasRecentlyCreated`. Un identificador de otra cuenta no
 * revela nada: se pide volver a abrir el formulario. Sin identificador, el alta se comporta como antes.
 */
class RegistrarEnvioUnico
{
    /**
     * @template TModelo of Model
     *
     * @param  class-string<TModelo>  $modelo  con columnas `token_envio` y `creado_por_id`
     * @param  Closure(): TModelo  $crear  alta transaccional que guarda `token_envio`
     * @return TModelo
     */
    public function ejecutar(string $modelo, User $actor, ?string $token, Closure $crear): Model
    {
        if ($token !== null && ($previo = $this->previo($modelo, $actor, $token))) {
            return $previo;
        }
        try {
            $nuevo = $crear();
        } catch (UniqueConstraintViolationException $e) {
            if ($token !== null && ($previo = $this->previo($modelo, $actor, $token))) {
                return $previo;
            }
            throw $e;
        }
        // Una transición posterior (p. ej. planificar) puede devolver la fila recargada.
        $nuevo->wasRecentlyCreated = true;

        return $nuevo;
    }

    /** @param class-string<Model> $modelo */
    private function previo(string $modelo, User $actor, string $token): ?Model
    {
        $previo = $modelo::query()->where('token_envio', $token)->first();
        if ($previo !== null && (int) $previo->creado_por_id !== $actor->id) {
            throw ValidationException::withMessages(['acceso' => 'El formulario ya no es válido. Vuelve a abrirlo e inténtalo de nuevo.']);
        }

        return $previo;
    }
}
