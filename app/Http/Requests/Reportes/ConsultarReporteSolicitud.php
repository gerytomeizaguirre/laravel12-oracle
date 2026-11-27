<?php

namespace App\Http\Requests\Reportes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M11.3: formato de los parámetros de un reporte (vista previa y exportación). Solo se aceptan escalares de los campos
 * listados; la existencia y el alcance de cada ID y la lista permitida de estados, tipos y criterios temporales los comprueba
 * ResolverFiltrosReporte. Cualquier otro parámetro (orden, columnas, rutas, SQL) se ignora: el orden de cada reporte es fijo.
 */
class ConsultarReporteSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $fecha = ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'];

        return [
            'reporte' => ['nullable', 'string', 'regex:/^[a-z]{1,40}$/'],
            'fecha' => ['nullable', 'string', 'regex:/^[a-z_]{1,20}$/'],
            'desde' => $fecha,
            'hasta' => $fecha,
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
            'proyecto' => ['nullable', 'integer', 'min:1'],
            'estado' => ['nullable', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'tipo' => ['nullable', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'desde.date_format' => 'La fecha inicial no es válida.',
            'hasta.date_format' => 'La fecha final no es válida.',
            '*.after_or_equal' => 'La fecha debe estar entre 2000 y 2099.',
            '*.before_or_equal' => 'La fecha debe estar entre 2000 y 2099.',
        ];
    }

    /** Un error de formato vuelve al reporte seleccionado (si su clave es válida) y nunca a una URL del navegador. */
    protected function getRedirectUrl(): string
    {
        $clave = $this->route('reporte') ?? $this->query('reporte');

        return route('reportes.index', is_string($clave) && preg_match('/^[a-z]{1,40}$/', $clave) === 1 ? ['reporte' => $clave] : []);
    }
}
