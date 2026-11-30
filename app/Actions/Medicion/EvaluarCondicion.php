<?php

namespace App\Actions\Medicion;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CondicionAlerta;
use App\Enums\EstadoAlertaCondicion;
use App\Models\AlertaCondicion;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Queries\Medicion\FacultadesMedicion;
use App\Support\Medicion\Medida;

/**
 * D-08 §3.3: compara una lectura válida de condición con la regla de SU medidor (sin límites universales). Fuera de
 * rango abre una alerta interna, o se asocia a la alerta ya abierta del mismo medidor y condición (sin duplicados ni
 * avisos repetidos). Nunca crea órdenes ni tickets, ni cambia el estado técnico, ni envía avisos externos.
 * Se ejecuta dentro de la transacción que marca los efectos de la lectura.
 */
class EvaluarCondicion
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private NotificarEvento $avisos,
        private FacultadesMedicion $facultades,
    ) {}

    public function evaluar(LecturaMedidor $lectura): ?AlertaCondicion
    {
        $medidor = Medidor::query()->with(['variable', 'activoMedido.proceso'])->lockForUpdate()->findOrFail($lectura->medidor_id);
        $valor = (string) $lectura->valor;
        [$condicion, $umbral] = match (true) {
            $medidor->umbral_maximo !== null && Medida::comparar($valor, (string) $medidor->umbral_maximo) > 0 => [CondicionAlerta::SobreMaximo, (string) $medidor->umbral_maximo],
            $medidor->umbral_minimo !== null && Medida::comparar($valor, (string) $medidor->umbral_minimo) < 0 => [CondicionAlerta::BajoMinimo, (string) $medidor->umbral_minimo],
            default => [null, null],
        };
        if ($condicion === null) {
            return null;
        }
        $clave = "m{$medidor->id}:{$condicion->value}";
        $abierta = AlertaCondicion::query()->where('abierta_clave', $clave)->lockForUpdate()->first();
        if ($abierta !== null) {
            AlertaCondicion::query()->whereKey($abierta->id)->update(['lecturas_asociadas' => $abierta->lecturas_asociadas + 1,
                'ultima_lectura_id' => $lectura->id, 'updated_at' => now()]);

            return $abierta->refresh();
        }

        $alerta = (new AlertaCondicion)->forceFill([
            'medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'variable_medicion_id' => $medidor->variable_medicion_id,
            'lectura_medidor_id' => $lectura->id, 'ultima_lectura_id' => $lectura->id, 'lecturas_asociadas' => 1, 'valor' => $valor,
            'condicion' => $condicion, 'umbral' => $umbral, 'medido_at' => $lectura->medido_at, 'estado' => EstadoAlertaCondicion::Abierta,
            'abierta_clave' => $clave,
        ]);
        $alerta->save();
        $this->auditoria->registrarMedicion('alerta_condicion.abierta', 'alerta_condicion', $alerta->id, null, ['estado'], [
            'medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'lectura_id' => $lectura->id,
            'condicion' => $condicion->value, 'estado' => EstadoAlertaCondicion::Abierta->value,
        ]);
        $this->avisos->despuesDelCommit('condicion.alerta', 'alerta_condicion', $alerta->id, 'abierta',
            $this->facultades->idsSupervisores($medidor->activoMedido->proceso), null,
            'Alerta de condición', "{$medidor->variable->nombre} del activo {$medidor->activoMedido->codigo}: {$condicion->etiqueta()}. Revisa la alerta y decide el seguimiento.");

        return $alerta;
    }
}
