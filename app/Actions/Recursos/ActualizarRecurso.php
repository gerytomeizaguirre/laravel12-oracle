<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Models\Recurso;
use App\Models\User;
use App\Queries\Recursos\OcupacionRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Modifica un recurso sin dejar reservas vigentes en una situación imposible: no cambia de área ni de
 * tipo con reservas vigentes, no reduce la cantidad por debajo de la máxima ocupación simultánea
 * comprometida y no pasa a mantenimiento o fuera de servicio mientras tenga reservas pendientes o
 * unidades entregadas. Bloqueo: recurso → reservas (lecturas bloqueantes con datos actuales).
 */
class ActualizarRecurso
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarAreaRecurso $areas,
        private OcupacionRecurso $ocupacion,
    ) {}

    public function ejecutar(User $actor, Recurso $recurso, array $datos): Recurso
    {
        return DB::transaction(function () use ($actor, $recurso, $datos) {
            $recurso = Recurso::query()->lockForUpdate()->findOrFail($recurso->getKey());
            Gate::forUser($actor)->authorize('update', $recurso);

            $recurso->forceFill(CrearRecurso::normalizar($datos));
            $campos = array_keys($recurso->getDirty());
            $vigentes = $recurso->reservas()->vigentes()->lockForUpdate()->orderBy('inicio')->get();
            $listar = fn ($reservas) => $reservas->take(5)->pluck('codigo')->implode(', ').($reservas->count() > 5 ? '…' : '');

            if (in_array('area_id', $campos, true)) {
                $this->areas->custodiable($actor, (int) $datos['area_id']);
                if ($vigentes->isNotEmpty()) {
                    throw ValidationException::withMessages(['area_id' => 'El área no puede cambiarse mientras el recurso tenga reservas vigentes ('.$listar($vigentes).').']);
                }
            }
            if (in_array('tipo', $campos, true) && $vigentes->isNotEmpty()) {
                throw ValidationException::withMessages(['tipo' => 'El tipo no puede cambiarse mientras el recurso tenga reservas vigentes ('.$listar($vigentes).').']);
            }
            if (in_array('cantidad_total', $campos, true) && $vigentes->isNotEmpty()) {
                // Lo comprometido desde ahora en adelante, incluidos los usos vencidos sin liberar.
                $ahora = CarbonImmutable::now();
                $comprometida = $this->ocupacion->maxima($vigentes, $ahora, $ahora->addYears(100), $ahora);
                if ($recurso->cantidad_total < $comprometida) {
                    throw ValidationException::withMessages(['cantidad_total' => "La cantidad total no puede ser menor que la ocupación comprometida en reservas vigentes ({$comprometida})."]);
                }
            }
            if (in_array('estado', $campos, true) && ! $recurso->estado->habilitado() && $vigentes->isNotEmpty()) {
                // Sin reservas vigentes: las pendientes se cancelan antes (con motivo) y las entregadas se liberan.
                $enUso = $vigentes->where('estado', EstadoReserva::EnUso);
                $pendientes = $vigentes->where('estado', EstadoReserva::Reservada);
                throw ValidationException::withMessages(['estado' => 'Antes de pasar el recurso a «'.mb_strtolower(EstadoRecurso::from($datos['estado'])->etiqueta()).'» '
                    .implode(' y ', array_filter([
                        $pendientes->isNotEmpty() ? 'cancela con motivo las reservas pendientes ('.$listar($pendientes).')' : null,
                        $enUso->isNotEmpty() ? 'libera las unidades en uso ('.$listar($enUso).')' : null,
                    ])).'.']);
            }

            $valores = [];
            foreach (array_intersect($campos, CrearRecurso::CON_VALORES) as $campo) {
                $valores[$campo] = ['antes' => $recurso->getRawOriginal($campo), 'despues' => $recurso->getAttributes()[$campo]];
            }
            $recurso->save();

            if ($campos !== []) {
                $this->auditoria->registrarRecurso('recurso.actualizado', $recurso, $actor, $campos, $valores);
            }

            return $recurso;
        });
    }
}
