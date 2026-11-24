<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaOperacion
{
    public const ETIQUETAS = [
        'operacion.creada' => 'Operación registrada',
        'operacion.actualizada' => 'Datos de la operación modificados',
        'operacion.estado_cambiado' => 'Cambio de estado',
    ];

    private const CAMPOS = [
        'nombre' => 'nombre', 'objetivo' => 'objetivo', 'descripcion' => 'descripción',
    ];

    /** @return Collection<int, object{etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}> */
    public function recientes(Operacion $operacion, int $limite = 15): Collection
    {
        $eventos = DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'operacion')->where('e.entidad_id', $operacion->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($limite)
            ->get(['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'a.name as actor']);

        // Nombres resueltos al mostrar; la bitácora solo guarda identificadores.
        $valores = $eventos->map(fn (object $e) => json_decode((string) $e->valores, true) ?: []);
        $idsUsuarios = $valores->flatMap(fn (array $v) => array_values($v['supervisor_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $idsAreas = $valores->flatMap(fn (array $v) => array_values($v['area_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $personas = $idsUsuarios->isEmpty() ? collect() : User::query()->whereKey($idsUsuarios)->pluck('name', 'id');
        $areas = $idsAreas->isEmpty() ? collect() : Area::query()->whereKey($idsAreas)->get(['id', 'codigo', 'nombre'])->mapWithKeys(fn (Area $a) => [$a->id => $a->etiqueta()]);

        return $eventos->map(fn (object $e) => (object) [
            'etiqueta' => self::ETIQUETAS[$e->accion] ?? $e->accion,
            'detalle' => $this->detalle($e, $personas, $areas),
            'actor' => $e->actor,
            'fecha' => Carbon::parse($e->created_at),
        ]);
    }

    private function detalle(object $evento, Collection $personas, Collection $areas): ?string
    {
        $v = json_decode((string) $evento->valores, true) ?: [];
        $creada = $evento->accion === 'operacion.creada';
        $partes = [];
        $cambio = fn (string $campo, callable $texto) => $creada
            ? $texto($v[$campo]['despues'] ?? null)
            : $texto($v[$campo]['antes'] ?? null).' → '.$texto($v[$campo]['despues'] ?? null);

        if (isset($v['estado'])) {
            $partes[] = 'Estado: '.$cambio('estado', fn ($e) => EstadoOperacion::tryFrom((string) $e)?->etiqueta() ?? 'sin estado');
        }
        if (isset($v['area_id'])) {
            $partes[] = 'Área: '.$cambio('area_id', fn ($id) => $areas[$id] ?? 'sin área');
        }
        if (isset($v['supervisor_id'])) {
            $partes[] = 'Supervisor: '.$cambio('supervisor_id', fn ($id) => $personas[$id] ?? 'sin supervisor');
        }
        if (isset($v['prioridad'])) {
            $partes[] = 'Prioridad: '.$cambio('prioridad', fn ($p) => Prioridad::tryFrom((string) $p)?->etiqueta() ?? '—');
        }
        foreach (['fecha_inicio' => 'Inicio', 'fecha_limite' => 'Fecha límite'] as $campo => $texto) {
            if (isset($v[$campo])) {
                $partes[] = $texto.': '.$cambio($campo, fn ($f) => $f ? Carbon::parse($f)->format('d/m/Y') : '—');
            }
        }
        if ($evento->accion === 'operacion.actualizada') {
            $otros = array_intersect_key(self::CAMPOS, array_flip(json_decode((string) $evento->campos, true) ?: []));
            if ($otros !== []) {
                $partes[] = 'Campos: '.implode(', ', $otros);
            }
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}
