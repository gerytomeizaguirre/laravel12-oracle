<?php

namespace App\Actions\Medicion;

use App\Enums\EstadoLectura;
use App\Enums\TipoVariableMedicion;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Support\Medicion\Medida;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.3–2.4: coherencia de una lectura frente a las lecturas VÁLIDAS del mismo medidor. Rechaza lo imposible y
 * envía a revisión lo dudoso; nunca corrige en silencio.
 *
 * Rechazo: instante futuro; anterior a la instalación del medidor; en uso acumulado, valor menor que la última lectura
 * válida anterior (una regresión solo se admite como sustitución o reinicio formal del medidor).
 * Revisión: registro con más de `mantenimiento.lecturas.horas_revision` horas (72) de atraso; valor mayor que una
 * lectura válida posterior; mismo instante que otra lectura válida con distinto valor; horas de funcionamiento que
 * superan el tiempo real transcurrido desde la lectura anterior.
 */
class CoherenciaLectura
{
    /** @return array{0: EstadoLectura, 1: list<string>} */
    public function evaluar(Medidor $medidor, string $valor, CarbonImmutable $medido, CarbonImmutable $registrado, ?int $excluir = null): array
    {
        if ($medido->greaterThan($registrado->addMinute())) {
            throw ValidationException::withMessages(['medido_at' => 'La medición no puede estar en el futuro.']);
        }
        if ($medido->lessThan(CarbonImmutable::instance($medidor->instalado_at))) {
            throw ValidationException::withMessages(['medido_at' => 'La medición es anterior a la instalación del medidor.']);
        }
        $motivos = [];
        $limite = max(1, (int) config('mantenimiento.lecturas.horas_revision', 72));
        if ($medido->diffInMinutes($registrado) > $limite * 60) {
            $motivos[] = 'atraso';
        }

        if ($medidor->variable->tipo === TipoVariableMedicion::UsoAcumulado) {
            $validas = LecturaMedidor::query()->where('medidor_id', $medidor->id)->where('estado', EstadoLectura::Valida->value)
                ->when($excluir, fn ($q) => $q->whereKeyNot($excluir));
            $anterior = (clone $validas)->where('medido_at', '<=', $medido->utc()->format('Y-m-d H:i:s'))
                ->orderByDesc('medido_at')->orderByDesc('id')->first();
            $posterior = (clone $validas)->where('medido_at', '>', $medido->utc()->format('Y-m-d H:i:s'))
                ->orderBy('medido_at')->orderBy('id')->first();

            if ($anterior && $anterior->medido_at->equalTo($medido) && Medida::comparar($valor, (string) $anterior->valor) !== 0) {
                $motivos[] = 'mismo_instante';
            } elseif ($anterior && Medida::comparar($valor, (string) $anterior->valor) < 0) {
                throw ValidationException::withMessages(['valor' => 'El valor es menor que la última lectura válida anterior ('
                    .Medida::mostrar((string) $anterior->valor, $medidor->variable->decimales).' '.$medidor->variable->unidad
                    .'). Un medidor acumulado no retrocede: si se sustituyó o reinició, regístralo como sustitución del medidor.']);
            }
            if ($posterior && Medida::comparar($valor, (string) $posterior->valor) > 0) {
                $motivos[] = 'posterior_menor';
            }
            if ($anterior && $medidor->variable->codigo === 'horas_funcionamiento' && $medido->greaterThan($anterior->medido_at)) {
                $transcurridas = Medida::horasEntre(CarbonImmutable::instance($anterior->medido_at), $medido);
                if (Medida::comparar(Medida::restar($valor, (string) $anterior->valor), $transcurridas) > 0) {
                    $motivos[] = 'ritmo_imposible';
                }
            }
        }
        $motivos = array_values(array_unique($motivos));

        return [$motivos === [] ? EstadoLectura::Valida : EstadoLectura::EnRevision, $motivos];
    }
}
