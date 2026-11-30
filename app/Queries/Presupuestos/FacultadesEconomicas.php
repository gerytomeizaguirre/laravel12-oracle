<?php

namespace App\Queries\Presupuestos;

use App\Enums\ActoDesignacion;
use App\Enums\FacultadEconomica;
use App\Enums\Rol;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * D-04 §2.4: facultad económica por designación nominal vigente; el rol y la pertenencia a un área no la sustituyen.
 * Sin límites monetarios (D3).
 *
 * - `tiene()` considera solo designaciones ordinarias: es lo que consultan las Policies. Las designaciones
 *   excepcionales (D4) no conceden por sí solas acceso a pantallas ni a listados.
 * - `tieneParaActo()` añade la designación excepcional ligada a ese acto pendiente concreto, sin agotar. Las Actions la
 *   usan para revalidar con las filas bloqueadas.
 * - `tieneExcepcionEnOrden()` (Fase 6, integración con B-01): la Policy reconoce una excepción vigente y no agotada sobre
 *   algún acto de esa orden para abrir su expediente o la pantalla de decisión; la Action exige luego el acto exacto.
 */
class FacultadesEconomicas
{
    public function tiene(User $actor, Operacion $orden, FacultadEconomica $facultad, bool $soloNoTerminal = true): bool
    {
        if (! $this->cuentaElegible($actor) || ($soloNoTerminal && $orden->estado->terminal())) {
            return false;
        }
        $candidatas = $this->vigentes($actor, $facultad)->where('excepcional', false)->where('area_id', $orden->area_id)
            ->where(fn (Builder $q) => $q->whereNull('proceso_id')->orWhere('proceso_id', $orden->proceso_id))
            ->where(fn (Builder $q) => $q->whereNull('operacion_id')->orWhere('operacion_id', $orden->id));

        // La designación ordinaria se ejerce mientras el Supervisor siga a cargo del área y con acceso al proceso.
        // first() y no exists(): el bloqueo FOR UPDATE debe aplicarse a la fila, no a una subconsulta EXISTS.
        return $candidatas->first() !== null && $actor->supervisaArea((int) $orden->area_id) && $orden->procesoAlAlcance($actor);
    }

    /** D4: ordinaria o excepcional ligada exactamente a este acto pendiente (y a la versión del gasto). */
    public function tieneParaActo(User $actor, Operacion $orden, ActoDesignacion $acto, int $actoId, ?int $actoVersion = null): bool
    {
        if ($this->tiene($actor, $orden, $acto->facultad())) {
            return true;
        }

        return $this->excepcionDelActo($actor, $orden, $acto, $actoId, $actoVersion) !== null;
    }

    /**
     * D4 (§2.4.1): excepción vigente y no agotada (agotar la revoca) de esta orden sobre alguno de los tipos de acto
     * indicados. No concede listados ni otras órdenes; la facultad exigida es la del propio acto.
     *
     * @param  list<ActoDesignacion>  $actos
     */
    public function tieneExcepcionEnOrden(User $actor, Operacion $orden, array $actos): bool
    {
        if (! $this->cuentaElegible($actor) || $orden->estado->terminal()) {
            return false;
        }
        foreach ($actos as $acto) {
            $excepcion = $this->vigentes($actor, $acto->facultad())->where('excepcional', true)
                ->where('operacion_id', $orden->id)->where('area_id', $orden->area_id)->where('acto_tipo', $acto->value)->first();
            if ($excepcion !== null) {
                return true;
            }
        }

        return false;
    }

    public function excepcionDelActo(User $actor, Operacion $orden, ActoDesignacion $acto, int $actoId, ?int $actoVersion = null): ?DesignacionEconomica
    {
        if (! $this->cuentaElegible($actor) || $orden->estado->terminal()) {
            return null;
        }

        return $this->vigentes($actor, $acto->facultad())->where('excepcional', true)
            ->where('operacion_id', $orden->id)->where('area_id', $orden->area_id)
            ->where('acto_tipo', $acto->value)->where('acto_id', $actoId)
            ->where(fn (Builder $q) => $actoVersion === null ? $q->whereNull('acto_version') : $q->where('acto_version', $actoVersion))
            ->first();
    }

    private function cuentaElegible(User $actor): bool
    {
        return (bool) $actor->activo && $actor->rolDefinido() === Rol::Supervisor;
    }

    /** @return Builder<DesignacionEconomica> */
    private function vigentes(User $actor, FacultadEconomica $facultad): Builder
    {
        $ahora = now();
        $consulta = DesignacionEconomica::query()->where('user_id', $actor->id)->where('facultad', $facultad->value)
            ->where('activa', true)->where('vigente_desde', '<=', $ahora)
            ->where(fn (Builder $q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $ahora));
        // Dentro de una transacción, la designación queda bloqueada frente a una revocación concurrente.
        if (DB::transactionLevel() > 0) {
            $consulta->lockForUpdate();
        }

        return $consulta;
    }
}
