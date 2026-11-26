<?php

namespace App\Queries\Recursos;

use App\Models\Recurso;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * M9.2: disponibilidad de un recurso en un período [inicio, fin). Es orientativa y sin bloqueos: CrearReserva
 * repite el cálculo con el recurso y sus reservas bloqueados dentro de la transacción, de modo que «N disponibles»
 * no garantiza que sigan disponibles al guardar.
 *
 * La disponibilidad no es un valor permanente del recurso: es la capacidad menos la máxima ocupación simultánea
 * dentro del período (barrido de eventos de OcupacionRecurso, entregas vencidas sin liberar incluidas).
 * Si los datos son incoherentes (capacidad inválida u ocupación registrada mayor que la capacidad) el resultado
 * es «no verificable»: nunca se afirma una disponibilidad ficticia.
 */
class DisponibilidadRecurso
{
    public function __construct(private OcupacionRecurso $ocupacion) {}

    /**
     * @return array{capacidad: int, ocupacion_maxima: int, disponible: int, reservable: bool, verificable: bool,
     *     motivo: ?string, estado: string, estado_habilitado: bool, restriccion_tecnica: ?string}
     */
    public function consultar(Recurso $recurso, CarbonImmutable $inicio, CarbonImmutable $fin, int $cantidad, ?CarbonInterface $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $restriccion = $recurso->impedimentoTecnico();
        $capacidad = (int) $recurso->cantidad_total;
        $base = [
            'capacidad' => $capacidad,
            'estado' => $recurso->estado->etiqueta(),
            'estado_habilitado' => $recurso->estado->habilitado(),
            'restriccion_tecnica' => $restriccion,
        ];

        $periodoValido = $inicio->lt($fin);
        $ocupada = $periodoValido ? $this->ocupacion->maxima($this->ocupacion->vigentes($recurso->id, $inicio, $fin), $inicio, $fin, $ahora) : 0;
        $capacidadValida = $capacidad >= 1 && (! $recurso->esIndividual() || $capacidad === 1);
        if (! $capacidadValida || $ocupada > $capacidad) {
            return $base + ['ocupacion_maxima' => $ocupada, 'disponible' => 0, 'reservable' => false, 'verificable' => false,
                'motivo' => $capacidadValida
                    ? "No verificable: la ocupación registrada ({$ocupada}) supera la capacidad ({$capacidad}). Revisa las reservas del recurso."
                    : 'No verificable: la capacidad registrada del recurso no es válida para su modalidad.'];
        }

        $disponible = max(0, $capacidad - $ocupada);
        $motivo = match (true) {
            ! $periodoValido => 'El fin debe ser posterior al inicio.',
            $fin->lte($ahora) => 'El período ya terminó: no se reservan períodos pasados.',
            $cantidad < 1 || ($recurso->esIndividual() && $cantidad !== 1) => $recurso->esIndividual()
                ? 'Un recurso individual se consulta y reserva por unidad (cantidad 1).'
                : 'La cantidad debe ser un entero positivo.',
            ! $recurso->estado->habilitado() => 'El recurso está «'.$recurso->estado->etiqueta().'» y no admite reservas.',
            $restriccion !== null => $restriccion,
            $cantidad > $disponible => $recurso->esIndividual()
                ? 'El recurso ya está reservado o en uso en parte del período.'
                : 'Capacidad insuficiente: en algún instante del período solo quedan '.$recurso->formatearCantidad($disponible).'.',
            default => null,
        };

        return $base + ['ocupacion_maxima' => $ocupada, 'disponible' => $disponible, 'reservable' => $motivo === null,
            'verificable' => true, 'motivo' => $motivo];
    }
}
