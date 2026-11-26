<?php

namespace App\Queries\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Ocupación de recursos según sus reservas vigentes, con períodos [inicio, fin): dos períodos contiguos
 * no se solapan. Las reservas en uso ocupan hasta su liberación aunque hayan vencido. Las canceladas
 * y liberadas no ocupan. Las acciones llaman a estos métodos con el recurso ya bloqueado.
 */
class OcupacionRecurso
{
    /**
     * Reservas vigentes de los recursos indicados que pueden intersectar el período.
     *
     * @param  list<int>|int  $recursos
     * @return Collection<int, Reserva>
     */
    public function vigentes(array|int $recursos, CarbonInterface $inicio, CarbonInterface $fin, ?int $excluir = null, bool $bloquear = false): Collection
    {
        $consulta = Reserva::query()->vigentes()
            ->whereIn('recurso_id', (array) $recursos)
            ->when($excluir, fn ($q) => $q->whereKeyNot($excluir))
            // En uso: siempre candidata (puede seguir ocupando tras vencer). Reservada: solo si se cruza.
            ->where(fn ($q) => $q->where('estado', EstadoReserva::EnUso->value)
                ->orWhere(fn ($r) => $r->where('inicio', '<', CarbonImmutable::instance($fin)->utc())
                    ->where('fin', '>', CarbonImmutable::instance($inicio)->utc())));

        if ($bloquear) {
            // Lectura con bloqueo: lee la última versión confirmada aunque la transacción ya tenga una
            // instantánea anterior (REPEATABLE READ en MySQL), además de serializar con el recurso bloqueado.
            $consulta->lockForUpdate();
        }

        return $consulta->orderBy('inicio')->orderBy('id')->get();
    }

    /**
     * Máxima cantidad ocupada simultáneamente dentro de [inicio, fin), por barrido de eventos.
     *
     * @param  Collection<int, Reserva>  $reservas
     */
    public function maxima(Collection $reservas, CarbonInterface $inicio, CarbonInterface $fin, ?CarbonInterface $ahora = null): int
    {
        $ahora ??= now();
        $eventos = [];
        foreach ($reservas as $reserva) {
            // M9.3: tramos (período comprometido y, si venció en uso, solo las unidades aún no devueltas).
            foreach ($reserva->tramosOcupados($ahora) as [$desde, $hasta, $cantidad]) {
                $desde = max($desde->getTimestamp(), $inicio->getTimestamp());
                $hasta = min($hasta->getTimestamp(), $fin->getTimestamp());
                if ($desde < $hasta && $cantidad > 0) {
                    $eventos[] = [$desde, 1, $cantidad];
                    $eventos[] = [$hasta, 0, -$cantidad];
                }
            }
        }
        // En el mismo instante, las salidas se procesan antes que las entradas: [a, b) y [b, c) no se solapan.
        usort($eventos, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $actual = 0;
        $maxima = 0;
        foreach ($eventos as [, , $delta]) {
            $actual += $delta;
            $maxima = max($maxima, $actual);
        }

        return $maxima;
    }

    /**
     * Reservas que se cruzan con el período (para mostrar el conflicto).
     *
     * @param  Collection<int, Reserva>  $reservas
     * @return Collection<int, Reserva>
     */
    public function conflictos(Collection $reservas, CarbonInterface $inicio, CarbonInterface $fin, ?CarbonInterface $ahora = null): Collection
    {
        $ahora ??= now();

        return $reservas->filter(function (Reserva $reserva) use ($inicio, $fin, $ahora) {
            [$desde, $hasta] = $reserva->intervaloOcupado($ahora);

            return $desde->lt($fin) && $hasta->gt($inicio);
        })->values();
    }

    /**
     * Reservas entregadas (en uso) del recurso, incluidos los usos vencidos sin liberar.
     *
     * @return Collection<int, Reserva>
     */
    public function entregadas(int $recursoId, bool $bloquear = false): Collection
    {
        return Reserva::query()->where('recurso_id', $recursoId)->where('estado', EstadoReserva::EnUso->value)
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->orderBy('id')->get();
    }

    /** Unidades físicamente entregadas y no devueltas ahora (M9.3: descuenta devoluciones parciales). */
    public function enUso(int $recursoId, bool $bloquear = false): int
    {
        return (int) $this->entregadas($recursoId, $bloquear)->sum(fn (Reserva $r) => $r->cantidadPendiente());
    }

    /**
     * Ocupación en este momento: todo lo entregado (aunque haya vencido) más las reservas cuyo período
     * está en curso. Una sola consulta para toda la página del catálogo.
     *
     * @param  list<int>  $recursos
     * @return array<int, int> recurso_id => cantidad ocupada
     */
    public function actualPorRecurso(array $recursos): array
    {
        if ($recursos === []) {
            return [];
        }
        $ahora = CarbonImmutable::now()->utc();

        return Reserva::query()->vigentes()->whereIn('recurso_id', $recursos)
            ->where(fn ($q) => $q->where('estado', EstadoReserva::EnUso->value)
                ->orWhere(fn ($r) => $r->where('inicio', '<=', $ahora)->where('fin', '>', $ahora)))
            // M9.3: un uso vencido ocupa solo sus unidades pendientes; dentro del período, la cantidad comprometida.
            ->toBase()->groupBy('recurso_id')->selectRaw('recurso_id, sum(case when estado = ? and fin <= ? then cantidad - cantidad_devuelta else cantidad end) as ocupada',
                [EstadoReserva::EnUso->value, $ahora])
            ->pluck('ocupada', 'recurso_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Ocupación máxima por recurso en un período, para el catálogo (una consulta para toda la página).
     *
     * @param  list<int>  $recursos
     * @return array<int, int> recurso_id => cantidad ocupada
     */
    public function porRecurso(array $recursos, CarbonInterface $inicio, CarbonInterface $fin): array
    {
        if ($recursos === []) {
            return [];
        }
        $ahora = CarbonImmutable::now();

        return $this->vigentes($recursos, $inicio, $fin)->groupBy('recurso_id')
            ->map(fn (Collection $grupo) => $this->maxima($grupo, $inicio, $fin, $ahora))->all();
    }
}
