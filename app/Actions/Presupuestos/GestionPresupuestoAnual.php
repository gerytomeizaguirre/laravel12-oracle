<?php

namespace App\Actions\Presupuestos;

use App\Enums\TipoMovimientoPresupuesto;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Presupuestos\AvisosPresupuesto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Presupuesto anual institucional (versión reducida):
 * - el Supervisor financiero crea el presupuesto del año; su distribución entre infraestructuras, las reasignaciones
 *   y el cierre se gestionan en Finanzas (GestionFinanzas);
 * - el Supervisor registra compromisos, gastos reales e ingresos de sus mantenimientos contra la infraestructura del
 *   activo;
 * - un gasto puede liquidar un compromiso (lo sustituye: no se descuenta dos veces) y nunca supera el disponible.
 */
class GestionPresupuestoAnual
{
    public function __construct(private EstadoCuentaInfraestructura $cuentas) {}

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

            return $presupuesto;
        });
    }

    /** Compromiso, gasto real o ingreso real originado en un mantenimiento. */
    public function registrarMovimiento(User $actor, Mantenimiento $origen, array $datos): MovimientoPresupuesto
    {
        Gate::forUser($actor)->authorize('update', $origen);

        $movimiento = DB::transaction(function () use ($actor, $origen, $datos) {
            $tipo = TipoMovimientoPresupuesto::from($datos['tipo']);
            if (! in_array($tipo, TipoMovimientoPresupuesto::operativos(), true)) {
                throw ValidationException::withMessages(['tipo' => 'Tipo de movimiento no permitido.']);
            }
            $infraestructuraId = $origen->activo()->value('infraestructura_id');
            if ($infraestructuraId === null) {
                throw ValidationException::withMessages(['tipo' => 'El activo del mantenimiento no pertenece a una infraestructura.']);
            }
            $infraestructuraId = (int) $infraestructuraId;
            $fecha = $datos['fecha'];
            $presupuesto = PresupuestoAnual::query()->with('moneda')->where('anio', (int) substr($fecha, 0, 4))->lockForUpdate()->first();
            if (! $presupuesto || ! $this->cuentas->tieneAsignacion($presupuesto, $infraestructuraId)) {
                throw ValidationException::withMessages(['fecha' => 'No hay presupuesto anual asignado a la infraestructura en ese año.']);
            }
            $centavos = PresupuestoAnual::centavos($datos['monto']);
            if ($centavos <= 0) {
                throw ValidationException::withMessages(['monto' => 'El monto debe ser mayor que cero.']);
            }
            $balance = $this->cuentas->calcular($presupuesto, $infraestructuraId);
            $compromisoId = null;
            if ($tipo === TipoMovimientoPresupuesto::Gasto && ! empty($datos['compromiso_origen_id'])) {
                $compromiso = MovimientoPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
                    ->whereKey((int) $datos['compromiso_origen_id'])->where('tipo', TipoMovimientoPresupuesto::Compromiso->value)
                    ->where('mantenimiento_id', $origen->id)->first();
                if (! $compromiso) {
                    throw ValidationException::withMessages(['compromiso_origen_id' => 'El compromiso no corresponde a este origen.']);
                }
                $liquidado = MovimientoPresupuesto::query()->where('compromiso_origen_id', $compromiso->id)->get()
                    ->sum(fn ($m) => PresupuestoAnual::centavos($m->monto));
                $pendiente = PresupuestoAnual::centavos($compromiso->monto) - $liquidado;
                // La parte cubierta por el compromiso ya estaba reservada; solo el excedente consume disponible.
                if ($centavos - min($centavos, $pendiente) > $balance['disponible']) {
                    throw ValidationException::withMessages(['monto' => 'El excedente sobre el compromiso supera el saldo disponible de la infraestructura.']);
                }
                $compromisoId = $compromiso->id;
            } elseif ($tipo !== TipoMovimientoPresupuesto::Ingreso && $centavos > $balance['disponible']) {
                throw ValidationException::withMessages(['monto' => 'El monto supera el saldo disponible de la infraestructura ('
                    .PresupuestoAnual::formato($balance['disponible'], $presupuesto->moneda).').']);
            }
            $movimiento = self::movimiento($actor, $presupuesto, $infraestructuraId, 'mantenimiento', $tipo, $datos['descripcion'], $fecha,
                $centavos, $compromisoId, ['mantenimiento_id' => $origen->id]);
            EventoMantenimiento::registrar($actor, 'presupuesto.'.$tipo->value, $movimiento->referencia.' · '.$datos['descripcion'].' · '
                .PresupuestoAnual::formato($centavos, $presupuesto->moneda),
                ['mantenimiento_id' => $origen->id]);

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

    /**
     * Movimiento inmutable del estado de cuenta, con referencia MP-año-id.
     *
     * @param  array<string, int|null>  $vinculo  mantenimiento_id u orden_compra_id
     */
    public static function movimiento(User $actor, PresupuestoAnual $p, int $infraestructuraId, string $origen, TipoMovimientoPresupuesto $tipo,
        string $descripcion, string $fecha, int $centavos, ?int $compromisoId = null, array $vinculo = []): MovimientoPresupuesto
    {
        $m = new MovimientoPresupuesto;
        $m->forceFill($vinculo + ['presupuesto_anual_id' => $p->id, 'infraestructura_id' => $infraestructuraId, 'origen' => $origen,
            'tipo' => $tipo, 'descripcion' => mb_substr($descripcion, 0, 255), 'fecha' => $fecha,
            'monto' => number_format($centavos / 100, 2, '.', ''), 'moneda_id' => $p->moneda_id, 'compromiso_origen_id' => $compromisoId,
            'registrado_por_id' => $actor->id])->save();
        $m->forceFill(['referencia' => sprintf('MP-%d-%06d', $p->anio, $m->id)])->save();

        return $m;
    }
}
