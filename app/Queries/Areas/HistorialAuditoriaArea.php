<?php

namespace App\Queries\Areas;

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaArea
{
    public const ETIQUETAS = [
        'area.creada' => 'Área creada',
        'area.actualizada' => 'Datos del área modificados',
        'area.activada' => 'Área activada',
        'area.desactivada' => 'Área desactivada',
        'area.supervisor_retirado' => 'Supervisor retirado por cambio de rol o estado',
        'area.aprobador_designado' => 'Aprobador técnico designado',
        'area.aprobador_revocado' => 'Designación de aprobador técnico revocada',
    ];

    private const CAMPOS = [
        'codigo' => 'código', 'nombre' => 'nombre', 'descripcion' => 'descripción',
        'responsable_id' => 'responsable', 'activo' => 'estado', 'supervisores' => 'supervisores',
    ];

    /** @return Collection<int, object{etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}> */
    public function recientes(Area $area, int $limite = 10): Collection
    {
        $eventos = DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'area')->where('e.entidad_id', $area->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($limite)
            ->get(['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'a.name as actor']);

        // Resolver nombres de las personas referidas por identificador, sin guardarlos en la bitácora.
        $ids = $eventos->flatMap(function (object $e) {
            $v = json_decode((string) $e->valores, true) ?: [];

            return [
                ...array_values($v['responsable_id'] ?? []),
                ...array_values($v['supervisores']['antes'] ?? []),
                ...array_values($v['supervisores']['despues'] ?? []),
                $v['aprobador_id'] ?? null,
            ];
        })->filter(fn ($id) => is_int($id))->unique()->values();
        $nombres = $ids->isEmpty() ? collect() : User::query()->whereKey($ids)->pluck('name', 'id');

        return $eventos->map(fn (object $e) => (object) [
            'etiqueta' => self::ETIQUETAS[$e->accion] ?? $e->accion,
            'detalle' => $this->detalle($e, $nombres),
            'actor' => $e->actor,
            'fecha' => Carbon::parse($e->created_at),
        ]);
    }

    private function detalle(object $evento, Collection $nombres): ?string
    {
        $valores = json_decode((string) $evento->valores, true) ?: [];
        $partes = [];

        if (array_key_exists('responsable_id', $valores) && $evento->accion !== 'area.creada') {
            $antes = $valores['responsable_id']['antes'] ?? null;
            $despues = $valores['responsable_id']['despues'] ?? null;
            $partes[] = 'Responsable: '.($nombres[$antes] ?? 'sin responsable').' → '.($nombres[$despues] ?? 'sin responsable');
        }

        if (isset($valores['supervisores'])) {
            $agregados = array_diff($valores['supervisores']['despues'] ?? [], $valores['supervisores']['antes'] ?? []);
            $retirados = array_diff($valores['supervisores']['antes'] ?? [], $valores['supervisores']['despues'] ?? []);
            if ($agregados !== []) {
                $partes[] = 'Supervisores asignados: '.collect($agregados)->map(fn ($id) => $nombres[$id] ?? "#$id")->implode(', ');
            }
            if ($retirados !== []) {
                $partes[] = 'Supervisores retirados: '.collect($retirados)->map(fn ($id) => $nombres[$id] ?? "#$id")->implode(', ');
            }
        }

        if (isset($valores['aprobador_id'])) {
            $partes[] = 'Supervisor: '.($nombres[$valores['aprobador_id']] ?? 'cuenta no disponible');
        }

        if ($evento->accion === 'area.actualizada') {
            $otros = array_diff(json_decode((string) $evento->campos, true) ?: [], ['responsable_id', 'supervisores']);
            if ($otros !== []) {
                $partes[] = 'Campos: '.collect($otros)->map(fn ($c) => self::CAMPOS[$c] ?? $c)->implode(', ');
            }
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}
