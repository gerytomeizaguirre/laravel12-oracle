<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\CategoriaPresupuestaria;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use App\Models\VersionPresupuesto;

/**
 * M10.1 (UX-45): datos del panel de presupuesto. Solo se invoca tras autorizar verPresupuesto; las acciones
 * visibles dependen de las mismas habilidades que revalidan las acciones (gestionarPresupuesto y
 * decidirAutorizacion, más la separación de funciones).
 */
class PanelPresupuesto
{
    /** @return array<string, mixed> */
    public function datos(User $actor, Operacion $operacion, ?int $numeroVersion, ?int $partidaEnEdicion): array
    {
        $operacion->load(['area:id,codigo,nombre', 'supervisor:id,name', 'proceso:id,codigo,nombre', 'proyecto:id,operacion_id,codigo',
            'ocurrenciaPreventiva:id,plan_mantenimiento_id,operacion_id', 'ocurrenciaPreventiva.plan:id,codigo', 'ordenCorrectiva:id,operacion_id']);
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)
            ->with(['moneda:id,codigo,nombre', 'creadoPor:id,name'])->first();
        $gestiona = $actor->can('gestionarPresupuesto', $operacion);

        $datos = ['operacion' => $operacion, 'presupuesto' => $presupuesto, 'puedeGestionar' => $gestiona, 'versiones' => collect(),
            'version' => null, 'autorizada' => null, 'vigente' => null, 'puedeDecidir' => false, 'partidaEnEdicion' => null,
            'monedas' => collect(), 'categorias' => collect(), 'ultimaActualizacion' => null];
        if ($presupuesto === null) {
            $datos['monedas'] = $gestiona ? Moneda::query()->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']) : collect();

            return $datos;
        }

        $versiones = VersionPresupuesto::query()->where('presupuesto_id', $presupuesto->id)->orderByDesc('numero')
            ->with(['creadaPor:id,name', 'presentadaPor:id,name', 'solicitud:id,numero,estado,motivo_decision,decidida_at,decidida_por_id,solicitada_por_id,observaciones',
                'solicitud.decisor:id,name', 'partidas.categoria:id,codigo,nombre,activo'])->get();
        $vigente = $versiones->first();
        $version = ($numeroVersion !== null ? $versiones->firstWhere('numero', $numeroVersion) : null) ?? $vigente;
        $autorizada = $versiones->first(fn ($v) => $v->estado === EstadoVersionPresupuesto::Aprobada);

        $puedeDecidir = $vigente->estado === EstadoVersionPresupuesto::Presentada
            && $vigente->solicitud?->estado === EstadoSolicitudAutorizacion::Pendiente
            && ! in_array($actor->id, [(int) $vigente->creada_por_id, (int) $vigente->presentada_por_id, (int) $vigente->solicitud?->solicitada_por_id], true)
            && $actor->can('decidirAutorizacion', $operacion);

        $editable = $gestiona && $version->editable();
        $usadas = $version->partidas->pluck('categoria_presupuestaria_id')->all();

        return array_merge($datos, [
            'versiones' => $versiones, 'version' => $version, 'vigente' => $vigente, 'autorizada' => $autorizada, 'puedeDecidir' => $puedeDecidir,
            'editable' => $editable,
            'partidaEnEdicion' => $editable && $partidaEnEdicion !== null ? $version->partidas->firstWhere('id', $partidaEnEdicion) : null,
            // Activas y, para conservar partidas existentes, las desactivadas ya usadas en la versión.
            'categorias' => $editable ? CategoriaPresupuestaria::query()->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $usadas ?: [0]))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']) : collect(),
            'ultimaActualizacion' => $versiones->max('updated_at'),
        ]);
    }
}
