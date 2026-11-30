<?php

namespace App\Queries\Notificaciones;

use App\Enums\FacultadEconomica;
use App\Enums\Rol;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Presupuestos\FacultadesEconomicas;
use Illuminate\Support\Facades\Gate;

/**
 * M11.2: destinatarios que pueden determinarse con certeza a partir de las reglas vigentes. Se parte solo de las
 * designaciones explícitas de aprobador del área (M5.3) y se confirma cada candidato con la misma Policy que la acción
 * exigirá al decidir. No se infieren jefes de área ni se avisa a Administradores (D-04/D-05 pendientes).
 */
class DestinatariosAviso
{
    /** @param  list<int>  $excluidos  personas que la acción no permitirá decidir (solicitante, autor de la versión) */
    public function decisoresAutorizacion(Operacion $operacion, array $excluidos): array
    {
        return $this->candidatos($operacion, $excluidos, 'decidirAutorizacion');
    }

    /**
     * D-04 §2.4: aprobadores económicos con designación ordinaria vigente que la Policy dejaría decidir, sin quienes
     * participaron en la versión (D5). Sin límites monetarios (D3). Una lista vacía activa el aviso de D6.
     *
     * @param  list<int>  $excluidos
     * @return list<int>
     */
    public function decisoresPresupuesto(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Aprobador, 'decidirPresupuesto');
    }

    /** @param  list<int>  $excluidos  solicitante y autor del pago */
    public function decisoresPago(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Aprobador, 'autorizarPago');
    }

    /** @param  list<int>  $excluidos  autor del gasto */
    public function revisoresGasto(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Conciliador, 'confirmarGasto');
    }

    /** @param  list<int>  $excluidos  solicitante del cierre y quienes autorizaron pagos de la orden (B-08) */
    public function conciliadoresCierre(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Conciliador, 'decidirCierreFinanciero');
    }

    /** @param  list<int>  $excluidos  solicitante, participantes del gasto y quien lo confirmó (D-08, D-08-bis) */
    public function autorizadoresAnulacionGasto(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Conciliador, 'autorizarAnulacionGasto');
    }

    /** @param  list<int>  $excluidos  solicitante de la liberación o cancelación (D-14) */
    public function autorizadoresCierreCompromiso(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Aprobador, 'autorizarCierreCompromiso');
    }

    /** @param  list<int>  $excluidos  solicitante y participantes del pago (y, en la anulación, quien autorizó el pago) (B-06) */
    public function autorizadoresCorreccionPago(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Aprobador, 'autorizarCorreccionPago');
    }

    /** @param  list<int>  $excluidos  solicitante y quienes autorizaron pagos de la orden (D-24, orden cancelada) */
    public function conciliadoresCierreCancelacion(Operacion $operacion, array $excluidos): array
    {
        return $this->designados($operacion, $excluidos, FacultadEconomica::Conciliador, 'decidirCierreCancelacion', false);
    }

    /** @param  list<int>  $excluidos  solicitante, participantes del registro ajustado y del cierre certificado (D-22/D-23) */
    public function autorizadoresAjustePoscierre(Operacion $operacion, array $excluidos, FacultadEconomica $facultad): array
    {
        return $this->designados($operacion, $excluidos, $facultad, 'autorizarAjustePoscierre', false);
    }

    /** @return list<int> */
    private function designados(Operacion $operacion, array $excluidos, FacultadEconomica $facultad, string $habilidad, bool $soloNoTerminal = true): array
    {
        $ids = DesignacionEconomica::query()->where('area_id', $operacion->area_id)->where('excepcional', false)
            ->where('facultad', $facultad->value)->where('activa', true)->distinct()->pluck('user_id');

        return User::query()->whereKey($ids)->where('activo', true)->whereNotIn('id', $excluidos ?: [0])
            ->orderBy('id')->get()->filter(fn (User $u) => Gate::forUser($u)->allows($habilidad, $operacion)
                && app(FacultadesEconomicas::class)->tiene($u, $operacion, $facultad, $soloNoTerminal))
            ->map(fn (User $u) => (int) $u->id)->values()->all();
    }

    /** D6: Administradores activos que reciben el aviso de decisión sin persona independiente elegible. */
    public function administradores(): array
    {
        return User::query()->where('activo', true)->where('rol', Rol::Administrador->value)->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  list<int>  $excluidos */
    public function revisoresRecepcion(Operacion $operacion, array $excluidos): array
    {
        return $this->candidatos($operacion, $excluidos, 'revisarRecepcion');
    }

    /** @return list<int> */
    private function candidatos(Operacion $operacion, array $excluidos, string $habilidad): array
    {
        if ($operacion->area_id === null) {
            return [];
        }

        return User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)
            ->whereIn('id', fn ($q) => $q->select('user_id')->from('aprobadores_area')->where('area_id', $operacion->area_id)->where('activo', true))
            ->whereNotIn('id', $excluidos ?: [0])->orderBy('id')->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows($habilidad, $operacion))
            ->map(fn (User $u) => (int) $u->id)->values()->all();
    }
}
