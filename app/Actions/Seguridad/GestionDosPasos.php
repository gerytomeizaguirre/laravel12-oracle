<?php

namespace App\Actions\Seguridad;

use App\Models\User;
use App\Support\Seguridad\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Verificación en 2 pasos (D-35 provisional; docs/VERIFICACION_DOS_PASOS.md).
 *
 * - Activar: se genera un secreto pendiente y se confirma con la contraseña y un código válido de la aplicación
 *   autenticadora; entonces se entregan 8 códigos de recuperación de un solo uso (se guardan solo sus hashes).
 * - Desactivar o regenerar códigos: contraseña y un código vigente (o de recuperación).
 * - Restablecer: un Administrador, para otra cuenta, con motivo (pérdida del teléfono).
 * - Acceso: un código TOTP no se acepta dos veces (último intervalo usado); un código de recuperación se consume.
 * Nunca se audita el secreto ni los códigos.
 */
class GestionDosPasos
{
    public const CODIGOS_RECUPERACION = 8;

    private const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** Secreto pendiente de confirmar (se reutiliza mientras no se confirme). */
    public function iniciar(User $actor): string
    {
        return DB::transaction(function () use ($actor) {
            $usuario = User::query()->lockForUpdate()->findOrFail($actor->id);
            if ($usuario->tieneDosPasos()) {
                throw ValidationException::withMessages(['codigo' => 'La verificación en 2 pasos ya está activa.']);
            }
            if ($usuario->dos_pasos_secreto === null) {
                $usuario->forceFill(['dos_pasos_secreto' => Totp::generarSecreto(), 'dos_pasos_confirmado_at' => null,
                    'dos_pasos_recuperacion' => null, 'dos_pasos_ultimo_paso' => null])->save();
            }

            return (string) $usuario->dos_pasos_secreto;
        });
    }

    /** @return list<string> códigos de recuperación en claro (se muestran una sola vez). */
    public function confirmar(User $actor, ?string $contrasena, ?string $codigo): array
    {
        return DB::transaction(function () use ($actor, $contrasena, $codigo) {
            $usuario = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->contrasena($usuario, $contrasena);
            if ($usuario->tieneDosPasos() || $usuario->dos_pasos_secreto === null) {
                throw ValidationException::withMessages(['codigo' => 'Vuelve a iniciar la activación desde Mi perfil.']);
            }
            $paso = Totp::verificar((string) $usuario->dos_pasos_secreto, (string) $codigo);
            if ($paso === null) {
                throw ValidationException::withMessages(['codigo' => 'El código no es válido. Revisa la hora del teléfono e intenta con el código actual.']);
            }
            [$claros, $hashes] = $this->codigos();
            $usuario->forceFill(['dos_pasos_confirmado_at' => now(), 'dos_pasos_ultimo_paso' => $paso, 'dos_pasos_recuperacion' => $hashes])->save();
            $this->auditoria->registrar('seguridad.dos_pasos_activada', $usuario, ['dos_pasos']);

            return $claros;
        });
    }

    public function desactivar(User $actor, ?string $contrasena, ?string $codigo): void
    {
        DB::transaction(function () use ($actor, $contrasena, $codigo) {
            $usuario = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->contrasena($usuario, $contrasena);
            $this->exigirCodigo($usuario, $codigo);
            $this->limpiar($usuario);
            $this->auditoria->registrar('seguridad.dos_pasos_desactivada', $usuario, ['dos_pasos']);
        });
    }

    /** @return list<string> */
    public function regenerarCodigos(User $actor, ?string $contrasena, ?string $codigo): array
    {
        return DB::transaction(function () use ($actor, $contrasena, $codigo) {
            $usuario = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->contrasena($usuario, $contrasena);
            $this->exigirCodigo($usuario, $codigo);
            [$claros, $hashes] = $this->codigos();
            $usuario->forceFill(['dos_pasos_recuperacion' => $hashes])->save();
            $this->auditoria->registrar('seguridad.dos_pasos_codigos_regenerados', $usuario, ['dos_pasos']);

            return $claros;
        });
    }

    /** Un Administrador la quita de otra cuenta (pérdida del teléfono); la persona deberá activarla de nuevo. */
    public function restablecer(User $actor, User $usuario, ?string $motivo): void
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo_dos_pasos' => 'Explica por qué se restablece (de 10 a 1000 caracteres).']);
        }
        DB::transaction(function () use ($actor, $usuario) {
            $usuario = User::query()->lockForUpdate()->findOrFail($usuario->id);
            Gate::forUser($actor)->authorize('restablecerDosPasos', $usuario);
            if (! $usuario->tieneDosPasos() && $usuario->dos_pasos_secreto === null) {
                throw ValidationException::withMessages(['motivo_dos_pasos' => 'Esta cuenta no tiene verificación en 2 pasos.']);
            }
            $this->limpiar($usuario);
            $this->auditoria->registrar('seguridad.dos_pasos_restablecida', $usuario, ['dos_pasos', 'motivo'], $actor);
        });
    }

    /** Segundo paso del acceso: 'totp', 'recuperacion' o null si el código no es válido. */
    public function verificarAcceso(User $usuario, ?string $codigo): ?string
    {
        return DB::transaction(function () use ($usuario, $codigo) {
            $usuario = User::query()->lockForUpdate()->findOrFail($usuario->id);
            if (! $usuario->tieneDosPasos()) {
                return null;
            }
            $paso = Totp::verificar((string) $usuario->dos_pasos_secreto, (string) $codigo, $usuario->dos_pasos_ultimo_paso);
            if ($paso !== null) {
                $usuario->forceFill(['dos_pasos_ultimo_paso' => $paso])->save();

                return 'totp';
            }
            if ($this->consumirRecuperacion($usuario, (string) $codigo)) {
                return 'recuperacion';
            }

            return null;
        });
    }

    private function exigirCodigo(User $usuario, ?string $codigo): void
    {
        if (! $usuario->tieneDosPasos()) {
            throw ValidationException::withMessages(['codigo' => 'La verificación en 2 pasos no está activa.']);
        }
        $paso = Totp::verificar((string) $usuario->dos_pasos_secreto, (string) $codigo, $usuario->dos_pasos_ultimo_paso);
        if ($paso !== null) {
            $usuario->forceFill(['dos_pasos_ultimo_paso' => $paso])->save();

            return;
        }
        if (! $this->consumirRecuperacion($usuario, (string) $codigo)) {
            throw ValidationException::withMessages(['codigo' => 'El código no es válido.']);
        }
    }

    private function consumirRecuperacion(User $usuario, string $codigo): bool
    {
        $normalizado = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo) ?? '');
        if (strlen($normalizado) !== 8) {
            return false;
        }
        $hashes = $usuario->dos_pasos_recuperacion ?? [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($normalizado, $hash)) {
                unset($hashes[$i]);
                $usuario->forceFill(['dos_pasos_recuperacion' => array_values($hashes)])->save();
                $this->auditoria->registrar('seguridad.dos_pasos_recuperacion_usada', $usuario, ['dos_pasos']);

                return true;
            }
        }

        return false;
    }

    private function contrasena(User $usuario, ?string $contrasena): void
    {
        if (! is_string($contrasena) || ! Hash::check($contrasena, $usuario->password)) {
            throw ValidationException::withMessages(['contrasena_actual' => 'La contraseña no es correcta.']);
        }
    }

    private function limpiar(User $usuario): void
    {
        $usuario->forceFill(['dos_pasos_secreto' => null, 'dos_pasos_confirmado_at' => null, 'dos_pasos_recuperacion' => null,
            'dos_pasos_ultimo_paso' => null])->save();
    }

    /** @return array{0: list<string>, 1: list<string>} [claros con guion, hashes] */
    private function codigos(): array
    {
        $claros = [];
        $hashes = [];
        for ($i = 0; $i < self::CODIGOS_RECUPERACION; $i++) {
            $codigo = '';
            for ($j = 0; $j < 8; $j++) {
                $codigo .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
            }
            $claros[] = substr($codigo, 0, 4).'-'.substr($codigo, 4);
            $hashes[] = Hash::make($codigo);
        }

        return [$claros, $hashes];
    }
}
