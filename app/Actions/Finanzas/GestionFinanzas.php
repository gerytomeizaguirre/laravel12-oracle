<?php

namespace App\Actions\Finanzas;

use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoReasignacion;
use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\PresupuestoAnual;
use App\Models\ReasignacionPresupuesto;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Finanzas por infraestructura (versión reducida). El Supervisor financiero distribuye el presupuesto institucional
 * (puede quedar saldo sin distribuir), propone y ejecuta reasignaciones que decide el Supervisor de origen, y cierra
 * el ejercicio: el saldo disponible de cada infraestructura vuelve al presupuesto institucional.
 */
class GestionFinanzas
{
    public function __construct(private EstadoCuentaInfraestructura $cuentas) {}

    public function distribuir(User $actor, PresupuestoAnual $presupuesto, int $infraestructuraId, mixed $monto): AsignacionPresupuestoInfraestructura
    {
        Gate::forUser($actor)->authorize('finanzas.gestionar');

        return DB::transaction(function () use ($actor, $presupuesto, $infraestructuraId, $monto) {
            $presupuesto = $this->abierto($presupuesto);
            $infraestructura = InfraestructuraCritica::query()->whereKey($infraestructuraId)->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->first()
                ?? throw ValidationException::withMessages(['infraestructura_id' => 'Elige una infraestructura vigente.']);
            $importe = $this->importe($monto, 'monto', true);
            $asignacion = AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)
                ->where('infraestructura_id', $infraestructura->id)->lockForUpdate()->first();
            $anterior = $asignacion ? PresupuestoAnual::centavos($asignacion->monto) : 0;
            if (PresupuestoAnual::centavos($importe) - $anterior > $this->cuentas->sinDistribuir($presupuesto)) {
                throw ValidationException::withMessages(['monto' => 'Supera el presupuesto institucional sin distribuir ('
                    .PresupuestoAnual::formato($this->cuentas->sinDistribuir($presupuesto), $presupuesto->moneda).').']);
            }
            $estado = $this->cuentas->calcular($presupuesto, $infraestructura->id);
            if ($estado['disponible'] - $anterior + PresupuestoAnual::centavos($importe) < 0) {
                throw ValidationException::withMessages(['monto' => 'No puede quedar por debajo de lo ya comprometido y ejecutado por la infraestructura.']);
            }
            $asignacion ??= (new AsignacionPresupuestoInfraestructura)->forceFill(['presupuesto_anual_id' => $presupuesto->id, 'infraestructura_id' => $infraestructura->id]);
            $asignacion->forceFill(['monto' => $importe, 'asignado_por_id' => $actor->id])->save();

            return $asignacion;
        });
    }

    public function proponer(User $actor, PresupuestoAnual $presupuesto, int $origenId, int $destinoId, mixed $monto, mixed $motivo): ReasignacionPresupuesto
    {
        Gate::forUser($actor)->authorize('finanzas.gestionar');

        return DB::transaction(function () use ($actor, $presupuesto, $origenId, $destinoId, $monto, $motivo) {
            $presupuesto = $this->abierto($presupuesto);
            if ($origenId === $destinoId || InfraestructuraCritica::query()->whereKey([$origenId, $destinoId])->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->count() !== 2) {
                throw ValidationException::withMessages(['destino_infraestructura_id' => 'Elige dos infraestructuras vigentes distintas.']);
            }
            $importe = $this->importe($monto, 'monto');
            if (PresupuestoAnual::centavos($importe) > $this->cuentas->calcular($presupuesto, $origenId)['disponible']) {
                throw ValidationException::withMessages(['monto' => 'Supera el disponible de la infraestructura de origen.']);
            }
            $motivo = is_string($motivo) && mb_strlen(trim($motivo)) >= 10 ? trim($motivo) : throw ValidationException::withMessages(['motivo' => 'Explica la reasignación (al menos 10 caracteres).']);
            $r = (new ReasignacionPresupuesto)->forceFill(['presupuesto_anual_id' => $presupuesto->id, 'origen_infraestructura_id' => $origenId,
                'destino_infraestructura_id' => $destinoId, 'monto_propuesto' => $importe, 'estado' => EstadoReasignacion::Propuesta,
                'motivo' => $motivo, 'propuesto_por_id' => $actor->id]);
            $r->save();
            $r->forceFill(['codigo' => sprintf('REA-%d-%04d', $presupuesto->anio, $r->id)])->save();

            return $r;
        });
    }

    /** El Supervisor de la infraestructura de origen aprueba entre cero y lo propuesto; cero rechaza (con motivo). */
    public function decidir(User $actor, ReasignacionPresupuesto $reasignacion, mixed $monto, mixed $motivo): ReasignacionPresupuesto
    {
        return DB::transaction(function () use ($actor, $reasignacion, $monto, $motivo) {
            $r = ReasignacionPresupuesto::query()->lockForUpdate()->findOrFail($reasignacion->id);
            Gate::forUser($actor)->authorize('finanzas.decidirReasignacion', $r);
            if ($r->estado !== EstadoReasignacion::Propuesta) {
                throw ValidationException::withMessages(['reasignacion' => 'Esta reasignación ya fue decidida.']);
            }
            $texto = is_string($monto) ? trim($monto) : '';
            $aprobado = preg_match('/^0+(\.0+)?$/', $texto) ? '0.00' : $this->importe($texto, 'monto_aprobado');
            if (PresupuestoAnual::centavos($aprobado) > PresupuestoAnual::centavos($r->monto_propuesto)) {
                throw ValidationException::withMessages(['monto_aprobado' => 'Aprueba entre cero y lo propuesto.']);
            }
            $motivo = is_string($motivo) && trim($motivo) !== '' ? trim($motivo) : null;
            if ($aprobado === '0.00' && $motivo === null) {
                throw ValidationException::withMessages(['motivo_decision' => 'Para rechazar indica el motivo.']);
            }
            $estado = $aprobado === '0.00' ? EstadoReasignacion::Rechazada
                : (PresupuestoAnual::centavos($aprobado) === PresupuestoAnual::centavos($r->monto_propuesto) ? EstadoReasignacion::Aprobada : EstadoReasignacion::AprobadaParcial);
            $r->forceFill(['estado' => $estado, 'monto_aprobado' => $aprobado, 'decidido_por_id' => $actor->id, 'decidido_at' => now(), 'motivo_decision' => $motivo])->save();

            return $r;
        });
    }

    public function ejecutar(User $actor, ReasignacionPresupuesto $reasignacion): ReasignacionPresupuesto
    {
        Gate::forUser($actor)->authorize('finanzas.gestionar');

        return DB::transaction(function () use ($actor, $reasignacion) {
            $r = ReasignacionPresupuesto::query()->lockForUpdate()->findOrFail($reasignacion->id);
            $presupuesto = $this->abierto(PresupuestoAnual::query()->findOrFail($r->presupuesto_anual_id));
            if (! in_array($r->estado, [EstadoReasignacion::Aprobada, EstadoReasignacion::AprobadaParcial], true)) {
                throw ValidationException::withMessages(['reasignacion' => 'Solo se ejecuta una reasignación aprobada.']);
            }
            if (PresupuestoAnual::centavos($r->monto_aprobado) > $this->cuentas->calcular($presupuesto, (int) $r->origen_infraestructura_id)['disponible']) {
                throw ValidationException::withMessages(['reasignacion' => 'El origen ya no tiene disponible suficiente.']);
            }
            $r->forceFill(['estado' => EstadoReasignacion::Ejecutada, 'ejecutado_por_id' => $actor->id, 'ejecutado_at' => now()])->save();

            return $r;
        });
    }

    /** Cierre anual: abierto → en cierre → cerrado. Al cerrar, cada saldo disponible vuelve al institucional. */
    public function avanzarCierre(User $actor, PresupuestoAnual $presupuesto): PresupuestoAnual
    {
        Gate::forUser($actor)->authorize('finanzas.gestionar');

        return DB::transaction(function () use ($actor, $presupuesto) {
            $p = PresupuestoAnual::query()->lockForUpdate()->findOrFail($presupuesto->id);
            if ($p->estado === 'abierto') {
                $p->forceFill(['estado' => 'en_cierre'])->save();

                return $p;
            }
            if ($p->estado !== 'en_cierre') {
                throw ValidationException::withMessages(['presupuesto' => 'El ejercicio ya está cerrado.']);
            }
            if (ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $p->id)->whereIn('estado', ['propuesta', 'aprobada', 'aprobada_parcial'])->exists()) {
                throw ValidationException::withMessages(['presupuesto' => 'Hay reasignaciones sin resolver: ejecútalas o espera su decisión antes de cerrar.']);
            }
            foreach (AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $p->id)->lockForUpdate()->get() as $a) {
                $disponible = $this->cuentas->calcular($p, (int) $a->infraestructura_id)['disponible'];
                $a->forceFill(['saldo_devuelto' => number_format(max(0, $disponible) / 100, 2, '.', '')])->save();
            }
            $p->forceFill(['estado' => 'cerrado', 'cerrado_at' => now(), 'cerrado_por_id' => $actor->id])->save();

            return $p;
        });
    }

    private function abierto(PresupuestoAnual $presupuesto): PresupuestoAnual
    {
        $p = PresupuestoAnual::query()->with('moneda')->lockForUpdate()->findOrFail($presupuesto->id);
        if ($p->estado !== 'abierto') {
            throw ValidationException::withMessages(['presupuesto' => 'El ejercicio está en cierre o cerrado.']);
        }

        return $p;
    }

    private function importe(mixed $monto, string $campo, bool $ceroPermitido = false): string
    {
        $texto = is_string($monto) ? trim($monto) : (is_int($monto) ? (string) $monto : '');
        if ($ceroPermitido && preg_match('/^0+(\.0+)?$/', $texto)) {
            return '0.00';
        }

        return Dinero::monto($texto) ?? throw ValidationException::withMessages([$campo => 'Indica un importe mayor que cero, con hasta 2 decimales.']);
    }
}
