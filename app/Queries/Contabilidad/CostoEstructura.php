<?php

namespace App\Queries\Contabilidad;

use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Support\Collection;

/**
 * Costos de estructura (indirectos) de un período, solo para el Administrador.
 *
 * - Supervisión: el sueldo del período de cada Supervisor (jornada × días laborales × tarifa) menos lo que ya está en
 *   el costo de las tareas (sus horas ordinarias registradas), repartido en partes iguales entre las infraestructuras
 *   que supervisa. Un Supervisor sin infraestructuras va a «Administración general».
 * - Administración general: el sueldo del período de los Administradores. No se reparte por infraestructura.
 *
 * No se mezcla con el costo de cada mantenimiento: es el costo de dirigir la operación, que se suma al costo directo
 * para conocer el costo total.
 */
class CostoEstructura
{
    public function __construct(private CostosOperacion $costos, private AlcanceInfraestructura $alcance) {}

    /**
     * @return array{dias: int, infraestructuras: array<int, array{id: int, nombre: string, supervision: int, supervisores: list<array{nombre: string, centavos: int}>}>,
     *     administracion: int, administradores: list<array{nombre: string, centavos: int}>, supervision_sin_infraestructura: int, total: int}|null
     */
    public function para(User $actor, string $desde, string $hasta, ?int $infraestructuraId = null): ?array
    {
        if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Administrador) {
            return null;
        }
        $dias = Jornada::diasLaborales($desde, $hasta);
        $horasJornada = $dias * Jornada::horasDiarias();
        $tiempo = $this->costos->lineas($actor, new FiltrosCosto($desde, $hasta))->where('concepto', 'mano_obra')->groupBy('user_id');
        $nombres = InfraestructuraCritica::query()->get(['id', 'codigo', 'nombre'])->keyBy('id');
        $infra = [];
        $sinInfraestructura = 0;
        $administradores = [];

        $personal = User::query()->whereIn('rol', [Rol::Supervisor->value, Rol::Administrador->value])->where('activo', true)
            ->whereNotNull('tarifa_hora')->orderBy('name')->get(['id', 'name', 'rol', 'tarifa_hora', 'activo']);
        foreach ($personal as $u) {
            $propias = $tiempo[$u->id] ?? collect();
            $ordinarias = max(0, (float) $propias->sum('horas') - (float) $propias->sum('horas_extra'));
            $indirecto = (int) round(max(0, $horasJornada - $ordinarias) * Importe::centavos($u->tarifa_hora));
            if ($indirecto <= 0) {
                continue;
            }
            $mias = $u->rolDefinido() === Rol::Supervisor ? $this->alcance->gestionadas($u) : [];
            if ($mias === []) {
                $administradores[] = ['nombre' => $u->name.($u->rolDefinido() === Rol::Supervisor ? ' (Supervisor sin infraestructura)' : ''), 'centavos' => $indirecto];
                $sinInfraestructura += $u->rolDefinido() === Rol::Supervisor ? $indirecto : 0;

                continue;
            }
            // Partes iguales en centavos; el resto de la división va a la primera infraestructura.
            $parte = intdiv($indirecto, count($mias));
            foreach (array_values($mias) as $i => $id) {
                $monto = $parte + ($i === 0 ? $indirecto - $parte * count($mias) : 0);
                $infra[$id] ??= ['id' => $id, 'nombre' => isset($nombres[$id]) ? $nombres[$id]->codigo.' · '.$nombres[$id]->nombre : '#'.$id, 'supervision' => 0, 'supervisores' => []];
                $infra[$id]['supervision'] += $monto;
                $infra[$id]['supervisores'][] = ['nombre' => $u->name, 'centavos' => $monto];
            }
        }
        if ($infraestructuraId) {
            $infra = array_intersect_key($infra, [$infraestructuraId => true]);
            $administradores = [];
        }
        uasort($infra, fn ($a, $b) => strcmp($a['nombre'], $b['nombre']));
        $administracion = array_sum(array_column($administradores, 'centavos'));

        return ['dias' => $dias, 'infraestructuras' => $infra, 'administracion' => $administracion, 'administradores' => $administradores,
            'supervision_sin_infraestructura' => $sinInfraestructura, 'total' => array_sum(array_column($infra, 'supervision')) + $administracion];
    }

    /**
     * Costo total por infraestructura: directo (operación) + supervisión (indirecto).
     *
     * @param  list<array{id: int|string, nombre: string, conceptos: array<string, int>}>  $directo
     * @return Collection<int, array{nombre: string, directo: int, supervision: int, total: int}>
     */
    public static function combinar(array $directo, array $estructura): Collection
    {
        $filas = [];
        foreach ($directo as $d) {
            $filas[(int) $d['id']] = ['nombre' => $d['nombre'], 'directo' => (int) $d['conceptos']['operativo'], 'supervision' => 0];
        }
        foreach ($estructura['infraestructuras'] as $id => $e) {
            $filas[$id] ??= ['nombre' => $e['nombre'], 'directo' => 0, 'supervision' => 0];
            $filas[$id]['supervision'] = $e['supervision'];
        }

        return collect($filas)->map(fn ($f) => $f + ['total' => $f['directo'] + $f['supervision']])->sortByDesc('total');
    }
}
