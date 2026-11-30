<?php

namespace App\Actions\Presupuestos;

use App\Actions\Notificaciones\NotificarEvento;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;

/**
 * D6: cuando ninguna persona independiente puede decidir un acto económico, el acto queda pendiente (nunca se permite
 * la autoaprobación) y se avisa a los Administradores después del commit. El aviso identifica la orden, pero no
 * incluye importes, partidas, proveedores ni otros datos sensibles.
 */
class AvisarSinDecisorIndependiente
{
    public const MOTIVO = 'No hay una persona designada e independiente que pueda decidir este acto. Queda pendiente hasta que el Administrador registre una designación.';

    public function __construct(private NotificarEvento $notificar, private DestinatariosAviso $destinatarios) {}

    /** @param  list<int>  $elegibles  decisores independientes calculados con la misma Policy que exigirá la acción */
    public function avisarSiFalta(Operacion $orden, User $actor, string $transicion, array $elegibles): bool
    {
        if ($elegibles !== []) {
            return false;
        }
        $this->notificar->despuesDelCommit('economico.sin_decisor', 'operacion', $orden->id, 'sin-decisor-'.$transicion,
            $this->destinatarios->administradores(), $actor,
            "Decisión económica sin decisor independiente · {$orden->codigo}",
            'Hay una decisión económica pendiente en esta orden sin persona designada e independiente que pueda resolverla. Revisa las designaciones económicas del área.');

        return true;
    }
}
