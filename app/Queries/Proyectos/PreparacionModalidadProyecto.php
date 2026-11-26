<?php

namespace App\Queries\Proyectos;

use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoRequisito;
use App\Enums\ModalidadProyecto;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;

/**
 * M8.1: preparación de la modalidad con los datos que existen hoy.
 * - Personal institucional (interna y mixta): se comprueba con datos reales de M5, actividades vigentes de la orden
 *   central con responsable. La distribución por hitos llegará en M8.3.
 * - Contratistas y contratos (externa y mixta): M8.2 no existe, por lo que es «no verificable» y bloquea.
 * - Ejecutores externos asignados (externa y mixta): M8.3 no existe; «no verificable» y bloquea.
 * Nada se presenta como cumplido sin un registro que lo acredite.
 */
class PreparacionModalidadProyecto implements ControlPreparacionProyecto
{
    public function requisitos(Proyecto $proyecto): array
    {
        $requisitos = [];
        if ($proyecto->modalidad !== ModalidadProyecto::Externa) {
            $internas = Actividad::query()->where('operacion_id', $proyecto->operacion_id)
                ->where('estado', '!=', EstadoActividad::Cancelada->value)->whereNotNull('responsable_id')->count();
            $requisitos[] = new RequisitoCierre('personal_interno', 'Personal institucional asignado',
                $internas > 0 ? EstadoRequisito::Cumplido : EstadoRequisito::Pendiente,
                $internas > 0
                    ? "La orden central tiene {$internas} actividad(es) vigente(s) con responsable institucional (M5)."
                    : 'La orden central todavía no tiene actividades vigentes con responsable institucional (M5).');
        }
        if ($proyecto->modalidad->requiereEjecutoresExternos()) {
            $requisitos[] = new RequisitoCierre('contratos', 'Contratistas y contratos vigentes (M8.2)', EstadoRequisito::NoVerificable,
                'El catálogo de contratistas y los contratos se implementarán en M8.2. Declarar la modalidad no acredita un contrato.');
            $requisitos[] = new RequisitoCierre('ejecutores_externos', 'Ejecutores externos asignados (M8.3)', EstadoRequisito::NoVerificable,
                'Las asignaciones de trabajo a ejecutores externos se implementarán en M8.3.');
        }

        return $requisitos;
    }

    public function impedimentoParaIniciar(Operacion $operacion): ?string
    {
        $proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first();
        if ($proyecto === null) {
            return null;
        }
        $faltantes = array_filter($this->requisitos($proyecto), fn (RequisitoCierre $r) => ! $r->cumplido());
        if ($faltantes === []) {
            return null;
        }

        return "El proyecto {$proyecto->codigo} (modalidad ".mb_strtolower($proyecto->modalidad->etiqueta()).') no está listo para ejecutarse: '
            .implode('; ', array_map(fn (RequisitoCierre $r) => $r->etiqueta.' — '.mb_strtolower($r->estado->etiqueta()), $faltantes)).'.';
    }
}
