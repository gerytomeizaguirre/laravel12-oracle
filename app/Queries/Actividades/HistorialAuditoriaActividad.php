<?php

namespace App\Queries\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\Prioridad;
use App\Models\Actividad;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaActividad
{
    public const ETIQUETAS = [
        'actividad.creada' => 'Actividad registrada',
        'actividad.actualizada' => 'Datos de la actividad modificados',
        'actividad.estado_cambiado' => 'Cambio de estado',
        'actividad.avance_actualizado' => 'Avance actualizado',
        'actividad.tarea_creada' => 'Tarea agregada',
        'actividad.tarea_actualizada' => 'Tarea modificada',
        'actividad.tarea_completada' => 'Tarea completada',
        'actividad.tarea_cancelada' => 'Tarea cancelada',
        'actividad.nota_agregada' => 'Nota agregada',
        'actividad.evidencia_agregada' => 'Evidencia adjuntada',
    ];

    private const CAMPOS = ['nombre' => 'nombre', 'descripcion' => 'descripción', 'titulo' => 'título'];

    /** @return Collection<int, object{etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}> */
    public function recientes(Actividad $actividad, int $limite = 20): Collection
    {
        $eventos = DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'actividad')->where('e.entidad_id', $actividad->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($limite)
            ->get(['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'a.name as actor']);

        // Nombres y títulos resueltos al mostrar; la bitácora solo guarda identificadores.
        $valores = $eventos->map(fn (object $e) => json_decode((string) $e->valores, true) ?: []);
        $idsUsuarios = $valores->flatMap(fn (array $v) => array_values($v['responsable_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $idsTareas = $valores->flatMap(fn (array $v) => array_values($v['tarea_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $personas = $idsUsuarios->isEmpty() ? collect() : User::query()->whereKey($idsUsuarios)->pluck('name', 'id');
        $tareas = $idsTareas->isEmpty() ? collect() : Tarea::query()->where('actividad_id', $actividad->id)->whereKey($idsTareas)->pluck('titulo', 'id');

        return $eventos->map(fn (object $e) => (object) [
            'etiqueta' => self::ETIQUETAS[$e->accion] ?? $e->accion,
            'detalle' => $this->detalle($e, $personas, $tareas),
            'actor' => $e->actor,
            'fecha' => Carbon::parse($e->created_at),
        ]);
    }

    private function detalle(object $evento, Collection $personas, Collection $tareas): ?string
    {
        $v = json_decode((string) $evento->valores, true) ?: [];
        $creada = $evento->accion === 'actividad.creada';
        $partes = [];
        $cambio = fn (string $campo, callable $texto) => ($v[$campo]['antes'] ?? null) === null
            ? $texto($v[$campo]['despues'] ?? null)
            : $texto($v[$campo]['antes']).' → '.$texto($v[$campo]['despues'] ?? null);

        if (isset($v['tarea_id'])) {
            $partes[] = 'Tarea: '.($tareas[$v['tarea_id']['despues'] ?? null] ?? 'no disponible');
        }
        if (isset($v['estado'])) {
            $partes[] = 'Estado: '.$cambio('estado', fn ($e) => EstadoActividad::tryFrom((string) $e)?->etiqueta() ?? 'sin estado');
        }
        if (isset($v['responsable_id'])) {
            $partes[] = 'Responsable: '.$cambio('responsable_id', fn ($id) => $personas[$id] ?? 'sin responsable');
        }
        if (isset($v['prioridad'])) {
            $partes[] = 'Prioridad: '.$cambio('prioridad', fn ($p) => Prioridad::tryFrom((string) $p)?->etiqueta() ?? '—');
        }
        foreach (['fecha_inicio' => 'Inicio', 'fecha_limite' => 'Fecha límite'] as $campo => $texto) {
            if (isset($v[$campo])) {
                $partes[] = $texto.': '.$cambio($campo, fn ($f) => $f ? Carbon::parse($f)->format('d/m/Y') : '—');
            }
        }
        if (isset($v['avance_manual'])) {
            $partes[] = 'Avance: '.$cambio('avance_manual', fn ($a) => ((int) $a).' %');
        }
        if (isset($v['tareas']) && (int) ($v['tareas']['despues'] ?? 0) > 0) {
            $n = (int) $v['tareas']['despues'];
            $partes[] = $creada ? "$n ".($n === 1 ? 'tarea inicial' : 'tareas iniciales') : "$n ".($n === 1 ? 'tarea pendiente cancelada' : 'tareas pendientes canceladas');
        }
        if (in_array($evento->accion, ['actividad.actualizada', 'actividad.tarea_actualizada'], true)) {
            $otros = array_intersect_key(self::CAMPOS, array_flip(json_decode((string) $evento->campos, true) ?: []));
            if ($otros !== []) {
                $partes[] = 'Campos: '.implode(', ', $otros);
            }
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}
