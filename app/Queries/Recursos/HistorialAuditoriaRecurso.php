<?php

namespace App\Queries\Recursos;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\Rol;
use App\Enums\TipoRecurso;
use App\Models\Activo;
use App\Models\Area;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaRecurso
{
    public const ETIQUETAS = [
        'recurso.creado' => 'Recurso registrado',
        'recurso.actualizado' => 'Datos del recurso modificados',
        'recurso.inactivado' => 'Recurso inactivado',
        'recurso.reserva_creada' => 'Reserva registrada',
        'recurso.reserva_activada' => 'Recurso entregado (en uso)',
        'recurso.reserva_devuelta_parcial' => 'Devolución parcial registrada',
        'recurso.reserva_liberada' => 'Recurso devuelto y liberado',
        'recurso.reserva_cancelada' => 'Reserva cancelada',
    ];

    private const CAMPOS = ['nombre' => 'nombre', 'marca_modelo' => 'marca y modelo', 'numero_serie' => 'número de serie',
        'unidad' => 'unidad', 'ubicacion' => 'ubicación', 'descripcion' => 'descripción',
        'observaciones' => 'observaciones'];

    /** @return Collection<int, object{etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}> */
    public function recientes(Recurso $recurso, int $limite = 20, ?User $actor = null): Collection
    {
        $consulta = DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'recurso')->where('e.entidad_id', $recurso->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->select(['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'a.name as actor']);

        if ($actor?->rolDefinido() === Rol::Auditor) {
            $eventos = collect();
            $pagina = 1;
            do {
                $lote = (clone $consulta)->forPage($pagina++, 100)->get();
                $ids = $lote->filter(fn (object $e) => str_starts_with($e->accion, 'recurso.reserva_'))
                    ->map(fn (object $e) => json_decode((string) $e->valores, true)['reserva_id']['despues'] ?? null)
                    ->filter()->unique()->all();
                $visibles = Reserva::query()->visiblePara($actor)->where('recurso_id', $recurso->id)
                    ->whereKey($ids)->pluck('id')->flip();
                $eventos = $eventos->concat($lote->filter(fn (object $e) => ! str_starts_with($e->accion, 'recurso.reserva_')
                    || $visibles->has(json_decode((string) $e->valores, true)['reserva_id']['despues'] ?? null)));
            } while ($eventos->count() < $limite && $lote->count() === 100);
            $eventos = $eventos->take($limite);
        } else {
            $eventos = $consulta->limit($limite)->get();
        }

        // Códigos resueltos al mostrar; la bitácora solo guarda identificadores.
        $valores = $eventos->map(fn (object $e) => json_decode((string) $e->valores, true) ?: []);
        $ids = fn (string $campo) => $valores->flatMap(fn (array $v) => array_values($v[$campo] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $reservas = Reserva::query()->where('recurso_id', $recurso->id)->whereKey($ids('reserva_id'))->pluck('codigo', 'id');
        $operaciones = Operacion::query()->whereKey($ids('operacion_id'))->pluck('codigo', 'id');
        // M9.3: movimientos y personas responsables (nombre visible solo para quien ya ve el historial).
        $contexto['movimiento_id'] = MovimientoReserva::query()->whereKey($ids('movimiento_id'))->pluck('codigo', 'id');
        $contexto['responsable_id'] = User::query()->whereKey($ids('responsable_id'))->pluck('name', 'id');
        $areas = Area::query()->whereKey($ids('area_id'))->pluck('codigo', 'id');
        // M9.1: contexto organizativo (solo códigos; los nombres se consultan en cada módulo).
        $contexto += [
            'proceso_id' => Proceso::query()->whereKey($ids('proceso_id'))->pluck('codigo', 'id'),
            'subarea_id' => Subarea::query()->whereKey($ids('subarea_id'))->pluck('codigo', 'id'),
            'activo_id' => Activo::query()->whereKey($ids('activo_id'))->pluck('codigo', 'id'),
        ];

        return $eventos->map(fn (object $e) => (object) [
            'etiqueta' => self::ETIQUETAS[$e->accion] ?? $e->accion,
            'detalle' => $this->detalle($e, $reservas, $operaciones, $areas, $contexto),
            'actor' => $e->actor,
            'fecha' => Carbon::parse($e->created_at),
        ]);
    }

    /** @param  array<string, Collection>  $contexto */
    private function detalle(object $evento, Collection $reservas, Collection $operaciones, Collection $areas, array $contexto = []): ?string
    {
        $v = json_decode((string) $evento->valores, true) ?: [];
        $partes = [];
        $cambio = fn (string $campo, callable $texto) => ($v[$campo]['antes'] ?? null) === null
            ? $texto($v[$campo]['despues'] ?? null)
            : $texto($v[$campo]['antes']).' → '.$texto($v[$campo]['despues'] ?? null);

        if (isset($v['reserva_id'])) {
            $partes[] = 'Reserva '.($reservas[$v['reserva_id']['despues'] ?? null] ?? 'no disponible');
        }
        if (isset($v['operacion_id'])) {
            $partes[] = 'Operación '.($operaciones[$v['operacion_id']['despues'] ?? null] ?? 'no disponible');
        }
        if (isset($v['movimiento_id'])) {
            $partes[] = 'Movimiento '.($contexto['movimiento_id'][$v['movimiento_id']['despues'] ?? null] ?? 'no disponible');
        }
        if (isset($v['cantidad'])) {
            $partes[] = 'Cantidad: '.(int) $v['cantidad']['despues'];
        }
        if (isset($v['pendiente'])) {
            $partes[] = 'Pendiente: '.(int) $v['pendiente']['despues'];
        }
        if (isset($v['responsable_id']) && ($v['responsable_id']['despues'] ?? null) !== null) {
            $partes[] = ($evento->accion === 'recurso.reserva_activada' ? 'Receptor: ' : 'Devuelve: ').($contexto['responsable_id'][$v['responsable_id']['despues']] ?? 'cuenta no disponible');
        }
        if (isset($v['inicio'], $v['fin'])) {
            $formato = fn ($f) => $f ? Carbon::parse($f)->timezone(Operacion::ZONA)->format('d/m/Y H:i') : '—';
            $partes[] = 'Período: '.$formato($v['inicio']['despues']).' – '.$formato($v['fin']['despues']);
        }
        if (isset($v['reserva_estado'])) {
            $partes[] = 'Estado: '.$cambio('reserva_estado', fn ($e) => EstadoReserva::tryFrom((string) $e)?->etiqueta() ?? '—');
        }
        if (isset($v['estado'])) {
            $partes[] = 'Estado del recurso: '.$cambio('estado', fn ($e) => EstadoRecurso::tryFrom((string) $e)?->etiqueta() ?? '—');
        }
        if (isset($v['categoria'])) {
            $partes[] = 'Categoría: '.$cambio('categoria', fn ($c) => CategoriaRecurso::tryFrom((string) $c)?->etiqueta() ?? '—');
        }
        if (isset($v['tipo'])) {
            $partes[] = 'Tipo: '.$cambio('tipo', fn ($t) => TipoRecurso::tryFrom((string) $t)?->etiqueta() ?? '—');
        }
        if (isset($v['cantidad_total'])) {
            $partes[] = 'Cantidad total: '.$cambio('cantidad_total', fn ($c) => (string) (int) $c);
        }
        if (isset($v['area_id'])) {
            $partes[] = 'Área: '.$cambio('area_id', fn ($id) => $areas[$id] ?? '—');
        }
        foreach (['proceso_id' => 'Proceso', 'subarea_id' => 'Subárea', 'activo_id' => 'Activo M3'] as $campo => $texto) {
            if (($v[$campo]['antes'] ?? null) !== null || ($v[$campo]['despues'] ?? null) !== null) {
                $partes[] = $texto.': '.$cambio($campo, fn ($id) => $id === null ? 'ninguno' : ($contexto[$campo][$id] ?? 'no disponible'));
            }
        }
        if ($evento->accion === 'recurso.inactivado') {
            $partes[] = 'Motivo registrado en la ficha';
        }
        if ($evento->accion === 'recurso.actualizado') {
            $otros = array_intersect_key(self::CAMPOS, array_flip(json_decode((string) $evento->campos, true) ?: []));
            if ($otros !== []) {
                $partes[] = 'Campos: '.implode(', ', $otros);
            }
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}
