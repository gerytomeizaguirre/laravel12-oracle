<?php

namespace App\Actions\Inventario;

use App\Enums\EstadoLote;
use App\Models\EventoMantenimiento;
use App\Models\LoteMaterial;
use App\Models\Material;
use App\Models\ReporteDefectoMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Material defectuoso (versión reducida). El operador lo reporta desde su tarea con evidencia y se bloquea todo el
 * lote: en inventario no se entrega, lo entregado sin usar no se consume (se devuelve y se pide otro lote) y lo ya
 * consumido no se toca. El Supervisor que custodia el material libera el lote o confirma el defecto.
 */
class GestionDefectosMaterial
{
    public function reportar(User $actor, TareaTrabajo $tarea, LoteMaterial $lote, string $descripcion, ?UploadedFile $evidencia): ReporteDefectoMaterial
    {
        $tarea = TareaTrabajo::query()->with('mantenimiento.activo')->findOrFail($tarea->id);
        $m = $tarea->mantenimiento;
        if ($m === null || ! $tarea->asignadaA($actor) || $m->estado->cerrado()) {
            throw ValidationException::withMessages(['defecto' => 'Reporta el defecto desde una tarea tuya de un mantenimiento abierto.']);
        }
        $deTrabajo = Material::query()->whereKey($lote->material_id)->utilizablesEn((int) $m->areaId(),
            $m->activo?->proceso_id === null ? null : (int) $m->activo->proceso_id,
            $m->activo?->infraestructura_id === null ? null : (int) $m->activo->infraestructura_id)->exists();
        if (! $deTrabajo) {
            throw ValidationException::withMessages(['lote_material_id' => 'Elige un lote del inventario de este trabajo.']);
        }
        $archivo = $evidencia ? ArchivosPrivados::guardar($evidencia, 'defectos-material', 'evidencia') : null;
        try {
            return DB::transaction(function () use ($actor, $tarea, $lote, $descripcion, $archivo) {
                $actual = LoteMaterial::query()->lockForUpdate()->findOrFail($lote->id);
                if ($actual->estado !== EstadoLote::Disponible) {
                    throw ValidationException::withMessages(['lote_material_id' => 'El lote '.$actual->lote.' ya está '.mb_strtolower($actual->estado->etiqueta()).'.']);
                }
                $actual->forceFill(['estado' => EstadoLote::Bloqueado, 'bloqueado_at' => now(), 'bloqueado_por_id' => $actor->id,
                    'motivo_bloqueo' => $descripcion, 'decidido_at' => null, 'decidido_por_id' => null])->save();
                $reporte = (new ReporteDefectoMaterial)->forceFill(['lote_material_id' => $actual->id, 'tarea_trabajo_id' => $tarea->id,
                    'reportado_por_id' => $actor->id, 'descripcion' => $descripcion, 'evidencia_ruta' => $archivo['ruta'] ?? null,
                    'evidencia_nombre' => isset($archivo) ? mb_substr($archivo['nombre_original'], 0, 255) : null, 'estado' => ReporteDefectoMaterial::ABIERTO]);
                $reporte->save();
                $reporte->forceFill(['codigo' => sprintf('DEF-%06d', $reporte->id)])->save();
                EventoMantenimiento::registrar($actor, 'material.defecto_reportado', $reporte->codigo.' · lote '.$actual->lote.' bloqueado',
                    ['mantenimiento_id' => $tarea->mantenimiento_id, 'tarea_trabajo_id' => $tarea->id]);

                return $reporte;
            });
        } catch (\Throwable $e) {
            if ($archivo) {
                Storage::disk('privado')->delete($archivo['ruta']);
            }
            throw $e;
        }
    }

    /** El Supervisor que custodia el material libera el lote o confirma el defecto (con motivo). */
    public function decidir(User $actor, ReporteDefectoMaterial $reporte, bool $confirmar, string $motivo): ReporteDefectoMaterial
    {
        return DB::transaction(function () use ($actor, $reporte, $confirmar, $motivo) {
            $actual = ReporteDefectoMaterial::query()->lockForUpdate()->findOrFail($reporte->id);
            $lote = LoteMaterial::query()->with('material')->lockForUpdate()->findOrFail($actual->lote_material_id);
            Gate::forUser($actor)->authorize('gestiona', $lote->material);
            if ($actual->estado !== ReporteDefectoMaterial::ABIERTO) {
                throw ValidationException::withMessages(['defecto' => 'Este reporte ya fue decidido.']);
            }
            $lote->forceFill(['estado' => $confirmar ? EstadoLote::Defectuoso : EstadoLote::Disponible, 'decidido_at' => now(), 'decidido_por_id' => $actor->id])->save();
            $actual->forceFill(['estado' => $confirmar ? ReporteDefectoMaterial::CONFIRMADO : ReporteDefectoMaterial::LIBERADO,
                'decidido_por_id' => $actor->id, 'decidido_at' => now(), 'motivo_decision' => $motivo])->save();

            return $actual;
        });
    }
}
