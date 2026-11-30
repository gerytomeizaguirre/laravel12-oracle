<?php

namespace App\Queries\Qr;

use App\Models\Activo;
use App\Models\CodigoQr;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Fase 5 (D-09): resuelve un identificador QR o un código introducido a mano (RF-108) a las fichas que la cuenta puede
 * consultar. Inexistente, invalidado y sin permiso producen el mismo resultado vacío: nunca se revela si existe.
 */
class ResolverCodigoQr
{
    public const PATRON_TOKEN = '[A-Za-z0-9_-]{43}';

    public function porToken(User $actor, string $token): Activo|Recurso|null
    {
        if (preg_match('/^'.self::PATRON_TOKEN.'$/', $token) !== 1) {
            return null;
        }
        $codigo = CodigoQr::query()->where('token', $token)->where('estado', CodigoQr::VIGENTE)->first();

        return $codigo && Gate::forUser($actor)->allows('resolver', $codigo) ? $codigo->ficha() : null;
    }

    /**
     * Entrada manual: la URL o el identificador impreso, o el código de negocio (TAG) del activo o recurso, con las
     * mismas comprobaciones de alcance que la consulta de cada ficha.
     *
     * @return Collection<int, Activo|Recurso>
     */
    public function porEntrada(User $actor, string $entrada): Collection
    {
        $entrada = trim($entrada);
        if (preg_match('#(?:^|/q/)('.self::PATRON_TOKEN.')/?$#', $entrada, $coincidencia) === 1) {
            $ficha = $this->porToken($actor, $coincidencia[1]);
            if ($ficha) {
                return collect([$ficha]);
            }
        }
        $codigo = mb_strtoupper($entrada);
        $activos = Activo::query()->visiblePara($actor)->whereRaw('upper(activos.codigo) = ?', [$codigo])->limit(5)->get();
        $recursos = Recurso::query()->visiblePara($actor)->whereRaw('upper(recursos.codigo) = ?', [$codigo])->limit(5)->get();

        return $activos->concat($recursos)->filter(fn ($ficha) => Gate::forUser($actor)->allows('view', $ficha))->values();
    }
}
