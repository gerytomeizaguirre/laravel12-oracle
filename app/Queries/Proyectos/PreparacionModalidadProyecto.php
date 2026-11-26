<?php

namespace App\Queries\Proyectos;

use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoContrato;
use App\Enums\EstadoRequisito;
use App\Enums\ModalidadProyecto;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;

/** Evaluación documental M8.2; las asignaciones M8.3 siguen bloqueando la ejecución. */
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
            $contratos = $proyecto->contratos()->with('proveedores')->get();
            $acreditado = $contratos->contains(function ($contrato) {
                return $contrato->estado === EstadoContrato::Formalizado
                    && $contrato->fecha_formalizacion !== null
                    && $contrato->fecha_inicio->toDateString() <= Operacion::hoy()
                    && $contrato->fecha_vencimiento->toDateString() >= Operacion::hoy()
                    && $contrato->proveedores->isNotEmpty()
                    && $contrato->proveedores->every(fn ($proveedor) => $proveedor->activo)
                    && $contrato->documentos()->where('version_contrato', $contrato->version - 1)
                        ->where('tipo', 'contrato')->exists();
            });
            $requisitos[] = new RequisitoCierre('contratos', 'Contratistas y contratos vigentes (M8.2)',
                $acreditado ? EstadoRequisito::Cumplido : EstadoRequisito::Pendiente,
                $acreditado
                    ? 'Existe contrato formalizado, documentado y vigente con partes activas. No equivale a aprobación jurídica o financiera.'
                    : 'Falta un contrato formalizado y documentado, con partes activas y vigencia actual.');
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
