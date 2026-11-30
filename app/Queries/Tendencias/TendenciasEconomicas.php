<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use Illuminate\Support\Facades\DB;

/**
 * T7 — Movimientos económicos por fecha de registro. Solo hechos con fecha e importe inmutables (verificado en M10):
 * - versión presentada (presentada_at; sus partidas ya no se editan);
 * - autorización presupuestaria aprobada (decidida_at; «aprobada» es definitiva) con el total de su versión;
 * - compromiso activado (movimiento «activacion» con el importe al activarse);
 * - gasto confirmado (confirmado_at; el importe confirmado no se edita) y gasto anulado (anulado_at), como dos hechos;
 * - pago registrado (registrado_at; un pago registrado no se cancela);
 * - conciliaciones evaluadas y solicitudes de cierre (conteos; ninguna es un cierre confirmado).
 * Cada importe se suma solo con su moneda (Dinero); no hay saldos ni disponibles históricos: no existe un historial que
 * permita reconstruirlos sin inventar. No se modifica ninguna consulta de M10.5 ni M11.3.
 */
class TendenciasEconomicas extends GrupoTendencias
{
    public function clave(): string
    {
        return 'economico';
    }

    public function titulo(): string
    {
        return 'Movimientos económicos';
    }

    public function descripcion(): string
    {
        return 'Presupuestos presentados y autorizados, compromisos activados, gastos confirmados y anulados y pagos registrados por fecha de registro, por moneda.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('presupuestos.consultar') && $actor->can('viewAny', Operacion::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $ordenes = fn () => Operacion::query()->finanzasVisiblesPara($actor)
            ->when($filtros->area, fn ($q) => $q->where('operaciones.area_id', $filtros->area->id))
            ->when($filtros->proceso, fn ($q) => $q->where('operaciones.proceso_id', $filtros->proceso->id))
            ->select('operaciones.id');
        $presentadas = DB::table('versiones_presupuesto')->join('presupuestos', 'presupuestos.id', '=', 'versiones_presupuesto.presupuesto_id')
            ->whereIn('presupuestos.operacion_id', $ordenes())->whereNotNull('versiones_presupuesto.presentada_at');
        $aprobadas = DB::table('solicitudes_autorizacion')
            ->join('versiones_presupuesto', 'versiones_presupuesto.solicitud_autorizacion_id', '=', 'solicitudes_autorizacion.id')
            ->join('presupuestos', 'presupuestos.id', '=', 'versiones_presupuesto.presupuesto_id')
            ->join('monedas', 'monedas.id', '=', 'presupuestos.moneda_id')
            ->where('solicitudes_autorizacion.tipo', TipoAutorizacion::Presupuestaria->value)
            ->where('solicitudes_autorizacion.estado', EstadoSolicitudAutorizacion::Aprobada->value)
            ->whereIn('solicitudes_autorizacion.operacion_id', $ordenes())
            ->select(['solicitudes_autorizacion.decidida_at as instante', 'monedas.codigo as moneda', 'versiones_presupuesto.total_estimado as importe']);
        $activados = DB::table('movimientos_compromiso')
            ->join('compromisos_presupuestarios', 'compromisos_presupuestarios.id', '=', 'movimientos_compromiso.compromiso_presupuestario_id')
            ->join('presupuestos', 'presupuestos.id', '=', 'compromisos_presupuestarios.presupuesto_id')
            ->join('monedas', 'monedas.id', '=', 'presupuestos.moneda_id')
            ->where('movimientos_compromiso.tipo', TipoMovimientoCompromiso::Activacion->value)
            ->whereIn('presupuestos.operacion_id', $ordenes())
            ->select(['movimientos_compromiso.created_at as instante', 'monedas.codigo as moneda', 'movimientos_compromiso.importe as importe']);
        $gastos = fn (string $columna) => DB::table('gastos')->join('monedas', 'monedas.id', '=', 'gastos.moneda_id')
            ->whereIn('gastos.operacion_id', $ordenes())->whereNotNull("gastos.{$columna}")
            ->select(["gastos.{$columna} as instante", 'monedas.codigo as moneda', 'gastos.importe as importe']);
        $pagos = DB::table('pagos')->join('monedas', 'monedas.id', '=', 'pagos.moneda_id')
            ->whereIn('pagos.operacion_id', $ordenes())->whereNotNull('pagos.registrado_at')
            ->select(['pagos.registrado_at as instante', 'monedas.codigo as moneda', 'pagos.importe as importe']);

        return [
            $this->hechosPorInstante('presentadas', 'Versiones de presupuesto presentadas', $presentadas, 'versiones_presupuesto.presentada_at', $filtros,
                'Versiones presentadas a autorización en el intervalo (cada versión una vez).', 'versiones_presupuesto', 'Instante de presentación', 'versiones'),
            $this->importesPorInstante('aprobadas', 'Autorizaciones presupuestarias aprobadas', $aprobadas, $filtros,
                'Solicitudes presupuestarias aprobadas en el intervalo y el total estimado de la versión aprobada. Una versión posterior aprobada es otro hecho: no se netea con la anterior.',
                'solicitudes_autorizacion, versiones_presupuesto', 'Instante de la decisión (decidida_at)', 'solicitudes_autorizacion.decidida_at'),
            $this->importesPorInstante('compromisos', 'Compromisos activados', $activados, $filtros,
                'Compromisos activados en el intervalo, con el importe que tenían al activarse. Ajustes, liberaciones y cancelaciones posteriores no se restan aquí: un compromiso no es un gasto.',
                'movimientos_compromiso (tipo «activacion»)', 'Instante de la activación', 'movimientos_compromiso.created_at'),
            $this->importesPorInstante('gastos_confirmados', 'Gastos confirmados', $gastos('confirmado_at'), $filtros,
                'Gastos confirmados en el intervalo (incluidos los anulados después: su anulación es otro hecho, en la serie siguiente). Los pagos y comprobantes no multiplican el gasto.',
                'gastos', 'Instante de confirmación (confirmado_at)', 'gastos.confirmado_at'),
            $this->importesPorInstante('gastos_anulados', 'Gastos anulados', $gastos('anulado_at'), $filtros,
                'Gastos confirmados que se anularon en el intervalo. Una anulación no es un ingreso.', 'gastos', 'Instante de anulación (anulado_at)', 'gastos.anulado_at'),
            $this->importesPorInstante('pagos', 'Pagos registrados', $pagos, $filtros,
                'Pagos registrados como efectuados en el intervalo. Un pago no es un gasto adicional; los borradores y cancelados no cuentan.',
                'pagos', 'Instante de registro (registrado_at)', 'pagos.registrado_at'),
            $this->hechosPorInstante('conciliaciones', 'Conciliaciones evaluadas', DB::table('conciliaciones_financieras')->whereIn('operacion_id', $ordenes()),
                'conciliaciones_financieras.created_at', $filtros, 'Evaluaciones de conciliación registradas en el intervalo. Una conciliación no es un cierre financiero.',
                'conciliaciones_financieras', 'Instante de la evaluación', 'evaluaciones'),
            $this->hechosPorInstante('solicitudes_cierre', 'Solicitudes de cierre financiero', DB::table('cierres_financieros')->whereIn('operacion_id', $ordenes()),
                'cierres_financieros.solicitado_at', $filtros,
                'Solicitudes de cierre registradas en el intervalo. Ninguna es un cierre confirmado: el cierre definitivo sigue pendiente (RF-086, D-04/D-05).',
                'cierres_financieros', 'Instante de la solicitud', 'solicitudes'),
        ];
    }

    public function notas(): array
    {
        return [
            'Cada importe está en su moneda; nunca se suman ni convierten monedas distintas y no se usan tipos de cambio.',
            'Las fechas son de registro en SIGO (confirmación, registro, activación, decisión), no la fecha incurrida o de pago declarada.',
            'No hay saldos, disponibles ni desviaciones históricas: SIGO no guarda una fotografía por fecha y no se reconstruye. La situación acumulada actual está en el reporte R6.',
            'Una cifra de saldo presupuestario no equivale a dinero libre para nuevos compromisos sin una definición institucional.',
        ];
    }

    public function reportes(): array
    {
        return ['economico' => 'Reporte de situación económica (R6, acumulados)'];
    }
}
