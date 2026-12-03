<?php

namespace App\Actions\Presupuestos;

use App\Enums\TipoMovimientoPresupuesto;
use App\Models\Area;
use App\Models\AsignacionPresupuestoArea;
use App\Models\EventoMantenimiento;
use App\Models\HistorialAsignacionPresupuesto;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\Presupuestos\AvisosPresupuesto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Presupuesto anual por áreas:
 * - el Administrador crea el presupuesto del año y distribuye porcentajes (suma ≤ 100 %; el resto es saldo
 *   institucional no distribuido), con historial de cada cambio y su movimiento de asignación (no es efectivo);
 * - el Supervisor registra compromisos, gastos reales e ingresos de sus mantenimientos y proyectos contra el área;
 * - un gasto puede liquidar un compromiso (lo sustituye: no se descuenta dos veces) y nunca supera el disponible.
 */
class GestionPresupuestoAnual
{
    public function crear(User $actor, array $datos): PresupuestoAnual
    {
        Gate::forUser($actor)->authorize('create', PresupuestoAnual::class);

        return DB::transaction(function () use ($actor, $datos) {
            if (PresupuestoAnual::query()->where('anio', $datos['anio'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['anio' => 'Ya existe un presupuesto para ese año.']);
            }
            $moneda = Moneda::query()->where('activo', true)->find($datos['moneda_id']);
            if (! $moneda) {
                throw ValidationException::withMessages(['moneda_id' => 'Selecciona una moneda activa.']);
            }
            $presupuesto = new PresupuestoAnual;
            $presupuesto->forceFill(['anio' => $datos['anio'], 'moneda_id' => $moneda->id, 'monto_total' => $datos['monto_total'],
                'demostrativo' => (bool) ($datos['demostrativo'] ?? false), 'descripcion' => $datos['descripcion'] ?? null,
                'creado_por_id' => $actor->id])->save();
            $this->historial($actor, $presupuesto, null, 'presupuesto.creado', null, null, null, PresupuestoAnual::centavos($presupuesto->monto_total), null);

            return $presupuesto;
        });
    }

    /** @param array<int|string, string|float|null> $porcentajes area_id => porcentaje (vacío o 0 retira el área) */
    public function distribuir(User $actor, PresupuestoAnual $presupuesto, array $porcentajes, ?string $motivo): void
    {
        Gate::forUser($actor)->authorize('update', $presupuesto);

        DB::transaction(function () use ($actor, $presupuesto, $porcentajes, $motivo) {
            $actual = PresupuestoAnual::query()->with('asignaciones')->lockForUpdate()->findOrFail($presupuesto->id);
            $limpios = [];
            foreach ($porcentajes as $areaId => $valor) {
                $valor = round((float) ($valor ?? 0), 2);
                if ($valor < 0 || $valor > 100) {
                    throw ValidationException::withMessages(['porcentajes' => 'Cada porcentaje debe estar entre 0 y 100.']);
                }
                $limpios[(int) $areaId] = $valor;
            }
            $areasValidas = Area::query()->whereIn('id', array_keys($limpios))->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($areasValidas) !== count($limpios)) {
                throw ValidationException::withMessages(['porcentajes' => 'Hay áreas no válidas en la distribución.']);
            }
            $total = round(array_sum($limpios), 2);
            if ($total > 100) {
                throw ValidationException::withMessages(['porcentajes' => "La suma de porcentajes ({$total} %) supera el 100 %."]);
            }
            foreach ($limpios as $areaId => $nuevo) {
                $asignacion = $actual->asignaciones->firstWhere('area_id', $areaId);
                $anterior = $asignacion ? round((float) $asignacion->porcentaje, 2) : 0.0;
                if ($anterior === $nuevo) {
                    continue;
                }
                $montoAnterior = (int) round(PresupuestoAnual::centavos($actual->monto_total) * $anterior / 100);
                $montoNuevo = (int) round(PresupuestoAnual::centavos($actual->monto_total) * $nuevo / 100);
                // Reducir o retirar solo sobre el saldo realmente disponible: compromisos, gastos e historial se conservan.
                if ($montoNuevo < $montoAnterior) {
                    $retirable = $actual->retirableArea($areaId);
                    if ($montoAnterior - $montoNuevo > $retirable) {
                        $total = PresupuestoAnual::centavos($actual->monto_total);
                        $minimo = $total > 0 ? ceil(($montoAnterior - $retirable) * 10000 / $total) / 100 : 0;
                        $area = Area::query()->whereKey($areaId)->value('nombre');
                        throw ValidationException::withMessages(['porcentajes' => sprintf(
                            '%s: solo se puede retirar su saldo disponible (%s). El porcentaje mínimo es %s %%; lo comprometido y lo gastado se conservan.',
                            $area, PresupuestoAnual::formato($retirable, $actual->moneda), number_format($minimo, 2, '.', ''))]);
                    }
                }
                if ($asignacion) {
                    $asignacion->forceFill(['porcentaje' => $nuevo])->save();
                } else {
                    (new AsignacionPresupuestoArea)->forceFill(['presupuesto_anual_id' => $actual->id, 'area_id' => $areaId, 'porcentaje' => $nuevo])->save();
                }
                $this->historial($actor, $actual, $areaId, $asignacion ? 'asignacion.modificada' : 'asignacion.creada', $anterior, $nuevo, $montoAnterior, $montoNuevo, $motivo);
                $this->movimiento($actor, $actual, $areaId, 'institucional', null, null, TipoMovimientoPresupuesto::Asignacion,
                    sprintf('Distribución %s %%%s', rtrim(rtrim(number_format($nuevo, 2, '.', ''), '0'), '.'), $motivo ? ' — '.$motivo : ''),
                    now()->toDateString(), ($montoNuevo - $montoAnterior) / 100);
                $actual->unsetRelation('movimientos');
            }
        });
    }

    /** Compromiso, gasto real o ingreso real originado en un mantenimiento o un proyecto. */
    public function registrarMovimiento(User $actor, Mantenimiento|Proyecto $origen, array $datos): MovimientoPresupuesto
    {
        Gate::forUser($actor)->authorize($origen instanceof Mantenimiento ? 'update' : 'gestionarObra', $origen);

        $movimiento = DB::transaction(function () use ($actor, $origen, $datos) {
            $tipo = TipoMovimientoPresupuesto::from($datos['tipo']);
            if (! in_array($tipo, TipoMovimientoPresupuesto::operativos(), true)) {
                throw ValidationException::withMessages(['tipo' => 'Tipo de movimiento no permitido.']);
            }
            $areaId = $origen instanceof Mantenimiento ? $origen->areaId() : $origen->operacion?->area_id;
            if ($areaId === null) {
                throw ValidationException::withMessages(['tipo' => 'El origen no tiene un área responsable.']);
            }
            $fecha = $datos['fecha'];
            $presupuesto = PresupuestoAnual::query()->with(['asignaciones', 'movimientos'])->where('anio', (int) substr($fecha, 0, 4))->lockForUpdate()->first();
            if (! $presupuesto || ! $presupuesto->asignaciones->firstWhere('area_id', (int) $areaId)) {
                throw ValidationException::withMessages(['fecha' => 'No hay presupuesto anual con asignación para el área en ese año.']);
            }
            $centavos = PresupuestoAnual::centavos($datos['monto']);
            if ($centavos <= 0) {
                throw ValidationException::withMessages(['monto' => 'El monto debe ser mayor que cero.']);
            }
            $balance = $presupuesto->balanceArea((int) $areaId);
            $compromisoId = null;
            if ($tipo === TipoMovimientoPresupuesto::Gasto && ! empty($datos['compromiso_origen_id'])) {
                $compromiso = $presupuesto->movimientos->first(fn ($m) => $m->id === (int) $datos['compromiso_origen_id']
                    && $m->tipo === TipoMovimientoPresupuesto::Compromiso
                    && ($origen instanceof Mantenimiento ? (int) $m->mantenimiento_id === $origen->id : (int) $m->proyecto_id === $origen->id));
                if (! $compromiso) {
                    throw ValidationException::withMessages(['compromiso_origen_id' => 'El compromiso no corresponde a este origen.']);
                }
                $liquidado = $presupuesto->movimientos->where('compromiso_origen_id', $compromiso->id)->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
                $pendiente = PresupuestoAnual::centavos($compromiso->monto) - $liquidado;
                // La parte cubierta por el compromiso ya estaba reservada; solo el excedente consume disponible.
                if ($centavos - min($centavos, $pendiente) > $balance['disponible']) {
                    throw ValidationException::withMessages(['monto' => 'El excedente sobre el compromiso supera el saldo disponible del área.']);
                }
                $compromisoId = $compromiso->id;
            } elseif ($tipo !== TipoMovimientoPresupuesto::Ingreso && $centavos > $balance['disponible']) {
                throw ValidationException::withMessages(['monto' => 'El monto supera el saldo disponible del área ('
                    .PresupuestoAnual::formato($balance['disponible'], $presupuesto->moneda).').']);
            }
            $movimiento = $this->movimiento($actor, $presupuesto, (int) $areaId, $origen instanceof Mantenimiento ? 'mantenimiento' : 'proyecto',
                $origen instanceof Mantenimiento ? $origen->id : null, $origen instanceof Proyecto ? $origen->id : null, $tipo,
                $datos['descripcion'], $fecha, $centavos / 100, $compromisoId);
            EventoMantenimiento::registrar($actor, 'presupuesto.'.$tipo->value, $movimiento->referencia.' · '.$datos['descripcion'].' · '
                .PresupuestoAnual::formato($centavos, $presupuesto->moneda),
                $origen instanceof Mantenimiento ? ['mantenimiento_id' => $origen->id] : ['proyecto_id' => $origen->id]);

            return $movimiento;
        });
        // Después del commit: el aviso nunca anticipa un movimiento revertido ni bloquea el registro.
        try {
            app(AvisosPresupuesto::class)->movimiento($movimiento);
        } catch (\Throwable $e) {
            report($e);
        }

        return $movimiento;
    }

    /** Reasignación entre áreas (Administrador): salida de una y entrada en otra; no es efectivo. */
    public function reasignar(User $actor, PresupuestoAnual $presupuesto, int $desde, int $hacia, string $monto, string $motivo): void
    {
        Gate::forUser($actor)->authorize('update', $presupuesto);

        DB::transaction(function () use ($actor, $presupuesto, $desde, $hacia, $monto, $motivo) {
            $actual = PresupuestoAnual::query()->with(['asignaciones', 'movimientos'])->lockForUpdate()->findOrFail($presupuesto->id);
            $centavos = PresupuestoAnual::centavos($monto);
            if ($desde === $hacia || $centavos <= 0 || ! $actual->asignaciones->firstWhere('area_id', $desde) || ! $actual->asignaciones->firstWhere('area_id', $hacia)) {
                throw ValidationException::withMessages(['monto' => 'Indica dos áreas distintas con asignación y un monto positivo.']);
            }
            if ($centavos > $actual->balanceArea($desde)['disponible']) {
                throw ValidationException::withMessages(['monto' => 'El área de origen no tiene saldo disponible suficiente.']);
            }
            $fecha = now()->toDateString();
            $this->movimiento($actor, $actual, $desde, 'institucional', null, null, TipoMovimientoPresupuesto::Reasignacion, 'Reasignación (salida) — '.$motivo, $fecha, -$centavos / 100);
            $this->movimiento($actor, $actual, $hacia, 'institucional', null, null, TipoMovimientoPresupuesto::Reasignacion, 'Reasignación (entrada) — '.$motivo, $fecha, $centavos / 100);
            $this->historial($actor, $actual, $desde, 'reasignacion.salida', null, null, null, -$centavos, $motivo);
            $this->historial($actor, $actual, $hacia, 'reasignacion.entrada', null, null, null, $centavos, $motivo);
        });
    }

    /**
     * Reducir o retirar la asignación de un área (Administrador): sale del área solo lo que tiene disponible y vuelve al
     * saldo institucional no distribuido. Compromisos, gastos y movimientos anteriores no se tocan; queda en el historial.
     */
    public function retirar(User $actor, PresupuestoAnual $presupuesto, int $areaId, string $monto, string $motivo): void
    {
        Gate::forUser($actor)->authorize('update', $presupuesto);

        DB::transaction(function () use ($actor, $presupuesto, $areaId, $monto, $motivo) {
            $actual = PresupuestoAnual::query()->with(['asignaciones', 'movimientos', 'moneda'])->lockForUpdate()->findOrFail($presupuesto->id);
            Gate::forUser($actor)->authorize('update', $actual);
            if (! $actual->asignaciones->firstWhere('area_id', $areaId)) {
                throw ValidationException::withMessages(['monto' => 'El área no tiene asignación en este presupuesto.']);
            }
            $centavos = PresupuestoAnual::centavos($monto);
            $retirable = $actual->retirableArea($areaId);
            if ($centavos <= 0) {
                throw ValidationException::withMessages(['monto' => 'El monto debe ser mayor que cero.']);
            }
            if ($centavos > $retirable) {
                throw ValidationException::withMessages(['monto' => 'Solo se puede retirar el saldo disponible del área ('
                    .PresupuestoAnual::formato($retirable, $actual->moneda).'); lo comprometido y lo gastado se conservan.']);
            }
            $this->movimiento($actor, $actual, $areaId, 'institucional', null, null, TipoMovimientoPresupuesto::Reasignacion,
                ($centavos === $retirable ? 'Retiro del saldo disponible' : 'Reducción de la asignación').' (vuelve al saldo institucional) — '.$motivo,
                now()->toDateString(), -$centavos / 100);
            $this->historial($actor, $actual, $areaId, 'asignacion.retirada', null, null, null, -$centavos, $motivo);
        });
    }

    private function movimiento(User $actor, PresupuestoAnual $p, ?int $areaId, string $origen, ?int $mantenimientoId, ?int $proyectoId,
        TipoMovimientoPresupuesto $tipo, string $descripcion, string $fecha, float $monto, ?int $compromisoId = null): MovimientoPresupuesto
    {
        $m = new MovimientoPresupuesto;
        $m->forceFill(['presupuesto_anual_id' => $p->id, 'area_id' => $areaId, 'origen' => $origen, 'mantenimiento_id' => $mantenimientoId,
            'proyecto_id' => $proyectoId, 'tipo' => $tipo, 'descripcion' => mb_substr($descripcion, 0, 255), 'fecha' => $fecha,
            'monto' => number_format($monto, 2, '.', ''), 'moneda_id' => $p->moneda_id, 'compromiso_origen_id' => $compromisoId,
            'registrado_por_id' => $actor->id])->save();
        $m->forceFill(['referencia' => sprintf('MP-%d-%06d', $p->anio, $m->id)])->save();

        return $m;
    }

    private function historial(User $actor, PresupuestoAnual $p, ?int $areaId, string $accion, ?float $pa, ?float $pn, ?int $ma, ?int $mn, ?string $motivo): void
    {
        (new HistorialAsignacionPresupuesto)->forceFill(['presupuesto_anual_id' => $p->id, 'area_id' => $areaId, 'accion' => $accion,
            'porcentaje_anterior' => $pa, 'porcentaje_nuevo' => $pn,
            'monto_anterior' => $ma === null ? null : $ma / 100, 'monto_nuevo' => $mn === null ? null : $mn / 100,
            'motivo' => $motivo, 'registrado_por_id' => $actor->id, 'created_at' => now()])->save();
    }
}
