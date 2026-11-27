<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** M10.1: elimina una partida de un borrador (las de versiones presentadas o decididas no se tocan; también lo impide la base). */
class EliminarPartida
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Operacion $operacion, int $versionId, int $partidaId): void
    {
        DB::transaction(function () use ($actor, $operacion, $versionId, $partidaId) {
            $operacion = $this->bloquear->orden($actor, $operacion);
            $presupuesto = $this->bloquear->presupuesto($operacion);
            $version = $this->bloquear->version($presupuesto, $versionId);
            $this->bloquear->exigirBorrador($version);
            $partida = PartidaPresupuesto::query()->whereKey($partidaId)->where('version_presupuesto_id', $version->id)->lockForUpdate()->firstOrFail();

            $partida->delete();
            $total = $this->bloquear->recalcular($version);

            $this->auditoria->registrarPresupuesto('presupuesto.partida_eliminada', $presupuesto, $actor, ['partida'], [
                'version_id' => $version->id, 'version_numero' => $version->numero, 'partida_id' => $partidaId, 'total_estimado' => $total,
            ]);
        });
    }
}
