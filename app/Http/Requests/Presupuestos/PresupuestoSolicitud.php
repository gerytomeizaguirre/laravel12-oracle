<?php

namespace App\Http\Requests\Presupuestos;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M10.1: base de los formularios de presupuesto. Autoriza con OperacionPolicy::gestionarPresupuesto y prohíbe
 * los campos internos que fija el servidor (estado, totales, importes, autor, aprobación, versión, orden).
 * Formato, alcance, estados y montos se revalidan en las acciones con la orden bloqueada.
 */
abstract class PresupuestoSolicitud extends FormRequest
{
    public const PROHIBIDOS = ['estado', 'total_estimado', 'importe', 'operacion_id', 'presupuesto_id', 'version_presupuesto_id', 'numero',
        'creado_por_id', 'creada_por_id', 'presentada_por_id', 'presentada_at', 'solicitud_autorizacion_id', 'decidida_por_id', 'orden',
        'version_base_id', 'huella', 'huella_envio'];

    public function authorize(): bool
    {
        return $this->user()?->can('gestionarPresupuesto', $this->route('operacion')) ?? false;
    }

    /** @return array<string, list<string>> */
    protected function prohibidos(): array
    {
        return array_fill_keys(self::PROHIBIDOS, ['prohibited']);
    }

    public function messages(): array
    {
        return ['*.prohibited' => 'Este dato lo calcula el sistema y no se acepta desde el formulario.'];
    }
}
