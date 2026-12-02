<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Models\Activo;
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
 *
 * M9.1:
 * - Concurrencia optimista con `version`: un formulario obsoleto se rechaza, salvo que repita exactamente el
 *   estado actual (doble envío), que se trata como sin cambios.
 * - El código es permanente. La modalidad no cambia si el recurso tiene cualquier reserva, vigente o histórica:
 *   las cantidades reservadas dejarían de ser coherentes con la nueva modalidad.
 * - Área, proceso, subárea y activo se revalidan con ValidarContextoRecurso y no cambian con reservas vigentes.
 * - Estas comprobaciones están centralizadas aquí para que M9.2 añada las del motor de reservas.
 */
class ActualizarRecurso
{
    private const CONTEXTO = ['area_id', 'proceso_id', 'subarea_id', 'activo_id'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarContextoRecurso $contexto,
        private OcupacionRecurso $ocupacion,
    ) {}

    /** @param  array<string, mixed>  $datos  incluye version */
    public function ejecutar(User $actor, Recurso $recurso, array $datos): Recurso
    {
        return DB::transaction(function () use ($actor, $recurso, $datos) {
            // Orden de bloqueos: activo(s) → recurso → proceso → subárea → reservas. El activo va primero, como en
            // GuardarActivo (activo → … → recursos que lo representan), para no invertir el orden entre ambas acciones.
            $previo = Recurso::query()->whereKey($recurso->getKey())->value('activo_id');
            $pedido = $datos['activo_id'] ?? null;
            $activos = collect([$previo, is_int($pedido) || (is_string($pedido) && ctype_digit($pedido)) ? $pedido : null])
                ->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
            if ($activos->isNotEmpty()) {
                Activo::query()->whereKey($activos->all())->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $recurso = Recurso::query()->lockForUpdate()->findOrFail($recurso->getKey());
            if (($recurso->activo_id === null ? null : (int) $recurso->activo_id) !== ($previo === null ? null : (int) $previo)) {
                throw ValidationException::withMessages(['version' => 'Otra persona modificó el recurso después de que abriste el formulario. Revisa los datos actuales y vuelve a intentarlo.']);
            }
            Gate::forUser($actor)->authorize('update', $recurso);
            // Facultad evaluada sobre el recurso bloqueado, antes de aplicar el formulario (un área nueva no la concede).
            $gestiona = Gate::forUser($actor)->allows('gestiona', $recurso);
            if (array_key_exists('codigo', $datos) && ReglasRecurso::codigo($datos['codigo']) !== $recurso->codigo) {
                throw ValidationException::withMessages(['codigo' => 'El código del recurso es permanente.']);
            }

            $recurso->forceFill(ReglasRecurso::normalizar($datos));
            if ((int) ($datos['version'] ?? 0) !== (int) $recurso->version) {
                if ($recurso->getDirty() === []) {
                    return $recurso;
                }
                throw ValidationException::withMessages(['version' => 'Otra persona modificó el recurso después de que abriste el formulario. Revisa los datos actuales y vuelve a intentarlo.']);
            }
            // B-30 (D-02 §2.4; D-12 §3.4): cambiar la disponibilidad (mantenimiento, fuera de servicio) es una decisión
            // operativa del Supervisor del área custodia.
            if ($recurso->isDirty('estado') && ! $gestiona) {
                throw ValidationException::withMessages(['estado' => 'El cambio de disponibilidad del recurso lo decide el Supervisor del área custodia; no forma parte de la administración del registro.']);
            }
            // D-12 §3.4: sin gestiona(), el único acto admitido es la custodia (área, con el proceso, la subárea y el activo
            // que deban acompañarla). Nombre, descripción, categoría, modalidad, cantidad o ubicación son datos del recurso
            // físico que mantiene el Supervisor del área custodia.
            $ajenos = array_values(array_diff(array_keys($recurso->getDirty()), self::CONTEXTO));
            if (! $gestiona && $ajenos !== []) {
                throw ValidationException::withMessages([$ajenos[0] => 'Como acto administrativo solo puedes asignar o cambiar el área custodia; los datos del recurso físico los mantiene el Supervisor del área custodia.']);
            }
            if (array_intersect(self::CONTEXTO, array_keys($recurso->getDirty())) !== []) {
                $recurso->forceFill($this->contexto->ejecutar($actor, (int) $recurso->area_id,
                    $recurso->proceso_id === null ? null : (int) $recurso->proceso_id,
                    $recurso->subarea_id === null ? null : (int) $recurso->subarea_id,
                    $recurso->activo_id === null ? null : (int) $recurso->activo_id, $recurso));
            }
            $campos = array_keys($recurso->getDirty());
            if ($campos === []) {
                return $recurso;
            }

            $vigentes = $recurso->reservas()->vigentes()->lockForUpdate()->orderBy('inicio')->get();
            $listar = fn ($reservas) => $reservas->take(5)->pluck('codigo')->implode(', ').($reservas->count() > 5 ? '…' : '');

            if (in_array('tipo', $campos, true) && $recurso->reservas()->exists()) {
                throw ValidationException::withMessages(['tipo' => $vigentes->isNotEmpty()
                    ? 'El tipo no puede cambiarse mientras el recurso tenga reservas vigentes ('.$listar($vigentes).').'
                    : 'La modalidad no puede cambiarse: el recurso tiene reservas históricas registradas con su modalidad actual.']);
            }
            // El activo antes que la subárea: elegir un activo puede fijar su subárea y el mensaje debe nombrar la causa.
            foreach (['area_id' => 'El área', 'proceso_id' => 'El proceso', 'activo_id' => 'El activo vinculado', 'subarea_id' => 'La subárea'] as $campo => $texto) {
                if (in_array($campo, $campos, true) && $vigentes->isNotEmpty()) {
                    throw ValidationException::withMessages([$campo => "{$texto} no puede cambiarse mientras el recurso tenga reservas vigentes (".$listar($vigentes).').']);
                }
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
                // M9.3 (RF-076): nada se cancela ni se libera por cambiar el estado; se informa qué resolver.
                $destino = mb_strtolower(EstadoRecurso::from($datos['estado'])->etiqueta());
                throw ValidationException::withMessages(['estado' => "No se puede pasar el recurso a «{$destino}» mientras existan compromisos pendientes. "
                    ."Antes de pasar el recurso a «{$destino}» "
                    .implode(' y ', array_filter([
                        $pendientes->isNotEmpty() ? 'cancela con motivo las reservas pendientes ('.$listar($pendientes).')' : null,
                        $enUso->isNotEmpty() ? 'libera las unidades en uso registrando su devolución ('.$listar($enUso).')' : null,
                    ])).'.']);
            }

            $recurso->version = (int) $recurso->version + 1;
            $valores = [];
            foreach (array_intersect([...$campos, 'version'], CrearRecurso::CON_VALORES) as $campo) {
                $valores[$campo] = ['antes' => $recurso->getRawOriginal($campo), 'despues' => $recurso->getAttributes()[$campo]];
            }
            $recurso->save();
            $this->auditoria->registrarRecurso('recurso.actualizado', $recurso, $actor, $campos, $valores);

            return $recurso;
        });
    }
}
