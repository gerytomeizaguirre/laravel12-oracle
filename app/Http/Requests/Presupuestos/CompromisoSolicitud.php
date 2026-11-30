<?php

namespace App\Http\Requests\Presupuestos;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M10.2: formularios de compromisos. Autoriza con gestionarPresupuesto (Administrador o Supervisor del área y
 * proceso; nunca Operador ni Auditor) y rechaza los campos que fija el servidor. Formato, alcance, estados,
 * disponibilidad y contrato se revalidan en las acciones con la orden y el presupuesto bloqueados.
 */
class CompromisoSolicitud extends FormRequest
{
    public const PROHIBIDOS = ['estado', 'importe_original', 'importe_vigente', 'operacion_id', 'presupuesto_id', 'moneda_id', 'responsable_id',
        'version_autorizada_id', 'codigo', 'huella', 'huella_envio', 'activado_at', 'cerrado_at', 'cerrado_por_id', 'contrato_version', 'actor_id'];

    /** Errores en su propia bolsa: no se mezclan con los formularios de partidas de la misma página. */
    protected $errorBag = 'compromiso';

    public function authorize(): bool
    {
        return $this->user()?->can('gestionarPresupuesto', $this->route('operacion')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $reglas = array_fill_keys(self::PROHIBIDOS, ['prohibited']) + [
            'formulario' => ['nullable', 'string', 'max:30'],
            'token_envio' => ['required', 'uuid'],
        ];

        return $reglas + match ($this->route()?->getName()) {
            'operaciones.presupuesto.compromisos.store' => [
                'concepto' => ['required', 'string', 'min:2', 'max:200'],
                'referencia' => ['nullable', 'string', 'max:100'],
                'importe' => ['required', 'string', 'max:20'],
                'partida_presupuesto_id' => ['nullable', 'integer', 'min:1'],
                'contrato_id' => ['nullable', 'integer', 'min:1'],
            ],
            'operaciones.presupuesto.compromisos.ajustar' => [
                'tipo' => ['required', 'in:incremento,reduccion'],
                'importe' => ['required', 'string', 'max:20'],
                'motivo' => ['required', 'string', 'min:5', 'max:2000'],
                'archivo' => ['nullable', 'file', 'max:10240'],
            ],
            'operaciones.presupuesto.compromisos.cerrar' => [
                'tipo' => ['required', 'in:liberacion,cancelacion,cumplimiento'],
                'motivo' => ['required', 'string', 'min:5', 'max:2000'],
                'archivo' => ['nullable', 'file', 'max:10240'],
            ],
            'operaciones.presupuesto.compromisos.contrato' => [
                'contrato_id' => ['required', 'integer', 'min:1'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            '*.prohibited' => 'Este dato lo calcula el sistema y no se acepta desde el formulario.',
            'token_envio.*' => 'El formulario caducó. Actualiza la página.',
            'motivo.min' => 'Indica el motivo (al menos 5 caracteres).',
        ];
    }
}
