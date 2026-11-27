<?php

namespace App\Actions\Notificaciones;

use App\Models\User;
use App\Notifications\AvisoInterno;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M11.2: registra avisos internos de un evento de negocio cuando la transacción que lo produjo se confirma
 * (DB::afterCommit). Si la transacción se revierte, no se notifica nada. Un fallo al registrar un aviso es secundario:
 * se anota sin datos sensibles y nunca interrumpe la operación principal, que ya está confirmada.
 *
 * - Destinatarios explícitos y determinables por la acción que llama; nunca difusiones globales ni roles completos.
 * - Sin duplicados (ids únicos), sin el propio actor y solo cuentas activas, comprobado al entregar.
 * - Clave de idempotencia: tipo + entidad + transición/versión + destinatario (índice único en notifications).
 */
class NotificarEvento
{
    /** @param  iterable<User|int|null>  $destinatarios */
    public function despuesDelCommit(string $tipo, string $entidadTipo, int $entidadId, string $transicion, iterable $destinatarios,
        ?User $actor, string $titulo, string $mensaje): void
    {
        $ids = [];
        foreach ($destinatarios as $destinatario) {
            $id = $destinatario instanceof User ? (int) $destinatario->getKey() : (int) $destinatario;
            if ($id > 0 && $id !== (int) $actor?->getKey()) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }

        DB::afterCommit(function () use ($tipo, $entidadTipo, $entidadId, $transicion, $ids, $titulo, $mensaje) {
            try {
                $usuarios = User::query()->whereIn('id', array_values($ids))->where('activo', true)->orderBy('id')->get();
            } catch (Throwable) {
                Log::warning('No se pudieron registrar avisos internos.', ['tipo' => $tipo]);

                return;
            }
            foreach ($usuarios as $usuario) {
                try {
                    $usuario->notify(new AvisoInterno($tipo, "{$tipo}:{$entidadTipo}:{$entidadId}:{$transicion}:{$usuario->id}",
                        $titulo, $mensaje, $entidadTipo, $entidadId));
                } catch (Throwable) {
                    Log::warning('No se pudo registrar un aviso interno.', ['tipo' => $tipo]);
                }
            }
        });
    }
}
