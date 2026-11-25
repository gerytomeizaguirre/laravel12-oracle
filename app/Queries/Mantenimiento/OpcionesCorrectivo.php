<?php

namespace App\Queries\Mantenimiento;

use App\Enums\Rol;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Operaciones\OpcionesContextoOrden;
use Illuminate\Support\Collection;

/**
 * M6.4: opciones del formulario de necesidad correctiva. Reutiliza el contexto de órdenes de M5.2 (procesos con
 * asignación explícita, subáreas activas, activos habilitados, averiados incluidos) y lo limita a procesos con área
 * que la cuenta gestiona. Supervisores y ejecutores llevan los procesos en los que cumplen las reglas de M5.
 * Es una ayuda visual: RegistrarMantenimientoCorrectivo revalida todo con filas bloqueadas.
 */
class OpcionesCorrectivo
{
    public function __construct(private OpcionesContextoOrden $contexto) {}

    /** @return array<string, Collection> */
    public function para(User $actor): array
    {
        $contexto = $this->contexto->para($actor);
        $areasGestionadas = $actor->rolDefinido() === Rol::Administrador ? null : $actor->idsAreasSupervisadas();
        $procesos = $contexto['procesos']->filter(fn (Proceso $p) => $p->activo && $p->area_id !== null
            && ($areasGestionadas === null || in_array((int) $p->area_id, array_map('intval', $areasGestionadas), true)))->values();
        $ids = $procesos->pluck('id')->all() ?: [0];
        $areaDe = $procesos->pluck('area_id', 'id');

        $personas = User::query()->where('activo', true)->whereIn('rol', [Rol::Supervisor->value, Rol::Operador->value])
            ->whereHas('procesos', fn ($q) => $q->whereIn('procesos.id', $ids)->where('proceso_usuario.activo', true))
            ->with(['procesos' => fn ($q) => $q->where('proceso_usuario.activo', true)->select('procesos.id'), 'areasSupervisadas' => fn ($q) => $q->where('areas.activo', true)->select('areas.id')])
            ->orderBy('name')->get(['id', 'name', 'rol', 'cargo', 'area_id']);
        // Procesos (de los ofrecidos) en los que la cuenta puede ser supervisor a cargo u operador ejecutor (reglas de M5).
        $aptos = fn (User $u) => $u->procesos->pluck('id')->filter(fn ($id) => ($area = $areaDe[$id] ?? null) !== null
            && ($u->rol === Rol::Supervisor->value ? $u->areasSupervisadas->contains('id', $area) : (int) $u->area_id === (int) $area))->implode(',');
        $lista = fn (string $rol) => $personas->where('rol', $rol)
            ->map(fn (User $u) => (object) ['id' => $u->id, 'name' => $u->name, 'cargo' => $u->cargo, 'procesos' => $aptos($u)])
            ->filter(fn ($u) => $u->procesos !== '')->values();

        return [
            'procesos' => $procesos,
            'subareas' => $contexto['subareas']->whereIn('proceso_id', $ids)->values(),
            'activos' => $contexto['activos']->whereIn('proceso_id', $ids)->values(),
            'supervisores' => $lista(Rol::Supervisor->value),
            'ejecutores' => $lista(Rol::Operador->value),
        ];
    }
}
