<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\ActoDesignacion;
use App\Enums\CausaRevocacionDesignacion;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * D11: revocación explícita, idempotente y auditable de designaciones económicas. Se ejecuta dentro de la transacción de
 * la acción que causa la pérdida del requisito (desactivar la cuenta, cambiar el rol, retirar del área o del proceso,
 * cerrar la orden o decidir el acto). Solo afecta a designaciones activas; una revocada nunca vuelve a activarse.
 * El vencimiento no necesita escritura: la vigencia se comprueba en cada uso.
 */
class RevocarDesignacionesEconomicas
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @return bool true si la designación estaba activa y quedó revocada; false si ya lo estaba (idempotente). */
    public function revocar(User $actor, DesignacionEconomica $designacion, CausaRevocacionDesignacion $causa, string $motivo): bool
    {
        $designacion = DesignacionEconomica::query()->lockForUpdate()->findOrFail($designacion->id);
        if (! $designacion->activa) {
            return false;
        }
        $designacion->forceFill(['activa' => false, 'clave_alcance' => null, 'revocada_at' => now(),
            'causa_revocacion' => $causa])->save();
        $designacion->eventos()->forceCreate(['actor_id' => $actor->id, 'accion' => 'revocada', 'causa' => $causa->value,
            'motivo' => trim($motivo), 'created_at' => now()]);
        $this->auditoria->registrar('usuario.designacion_economica_revocada', $designacion->usuario, ['designacion_economica'], $actor, [
            'designacion_id' => $designacion->id, 'facultad' => $designacion->facultad->value, 'causa' => $causa->value,
            'designacion_activa' => ['antes' => true, 'despues' => false],
        ]);

        return true;
    }

    /** Causas 1 y 2: cuenta desactivada o pérdida del rol Supervisor. Revoca todas sus designaciones activas. */
    public function porUsuario(User $actor, User $usuario, CausaRevocacionDesignacion $causa): int
    {
        return $this->revocarTodas($actor, DesignacionEconomica::query()->where('user_id', $usuario->id), $causa);
    }

    /** Causa 3: salida del área (solo designaciones ordinarias de esa área). */
    public function porSalidaArea(User $actor, int $usuarioId, int $areaId): int
    {
        return $this->revocarTodas($actor, DesignacionEconomica::query()->where('user_id', $usuarioId)
            ->where('area_id', $areaId)->where('excepcional', false), CausaRevocacionDesignacion::SalidaArea);
    }

    /** Causa 4: pérdida de la asignación al proceso (designaciones ordinarias limitadas a ese proceso). */
    public function porPerdidaProceso(User $actor, int $usuarioId, int $procesoId): int
    {
        // Incluye las limitadas a una orden de ese proceso aunque no indiquen el proceso de forma explícita.
        return $this->revocarTodas($actor, DesignacionEconomica::query()->where('user_id', $usuarioId)->where('excepcional', false)
            ->where(fn (Builder $q) => $q->where('proceso_id', $procesoId)
                ->orWhereIn('operacion_id', fn ($o) => $o->select('id')->from('operaciones')->where('proceso_id', $procesoId))),
            CausaRevocacionDesignacion::PerdidaProceso);
    }

    /** Causa 5: la orden vinculada llega a un estado terminal. */
    public function porOrdenTerminal(User $actor, Operacion $orden): int
    {
        return $this->revocarTodas($actor, DesignacionEconomica::query()->where('operacion_id', $orden->id),
            CausaRevocacionDesignacion::OrdenTerminal);
    }

    /** Causa 6: el acto excepcional quedó decidido o sustituido; la excepción se agota aunque no haya vencido. */
    public function agotarActo(User $actor, ActoDesignacion $acto, int $actoId): int
    {
        return $this->revocarTodas($actor, DesignacionEconomica::query()->where('excepcional', true)
            ->where('acto_tipo', $acto->value)->where('acto_id', $actoId), CausaRevocacionDesignacion::ActoAgotado);
    }

    /** @param  Builder<DesignacionEconomica>  $consulta */
    private function revocarTodas(User $actor, Builder $consulta, CausaRevocacionDesignacion $causa): int
    {
        $revocadas = 0;
        // Orden fijo por id para que dos revocaciones concurrentes bloqueen las filas en la misma secuencia.
        foreach ($consulta->where('activa', true)->orderBy('id')->lockForUpdate()->get() as $designacion) {
            $revocadas += $this->revocar($actor, $designacion, $causa, 'Revocación automática: '.$causa->etiqueta().'.') ? 1 : 0;
        }

        return $revocadas;
    }
}
