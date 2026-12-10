<?php

namespace App\Support\Reportes;

use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Convierte los parámetros ya validados en formato (ConsultarReporteSolicitud) en filtros del reporte. Cada ID se busca con
 * el scope visiblePara del usuario que solicita: un ID ajeno o inexistente se rechaza con el mismo mensaje, sin revelar si
 * existe. Estado, tipo y criterio temporal se comparan con las listas permitidas de la definición.
 */
class ResolverFiltrosReporte
{
    public function resolver(DefinicionReporte $reporte, User $actor, array $datos): FiltrosReporte
    {
        $admitidos = $reporte->filtros();
        foreach (DefinicionReporte::FILTROS as $filtro) {
            if (isset($datos[$filtro]) && ! in_array($filtro, $admitidos, true)) {
                throw self::error($reporte, "El filtro «{$filtro}» no aplica a este reporte.");
            }
        }

        $fecha = $datos['fecha'] ?? array_key_first($reporte->fechas());
        if (! array_key_exists($fecha, $reporte->fechas())) {
            throw self::error($reporte, 'El criterio de fecha no es válido para este reporte.');
        }
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Zona::hoy());
        $desde = $datos['desde'] ?? $hoy->startOfMonth()->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->endOfMonth()->toDateString();
        if ($hasta < $desde) {
            throw self::error($reporte, 'La fecha final no puede ser anterior a la inicial.');
        }
        $dias = CarbonImmutable::createFromFormat('!Y-m-d', $desde)->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $hasta)) + 1;
        if ($dias > CatalogoReportes::MAX_DIAS) {
            throw self::error($reporte, 'El período no puede superar '.CatalogoReportes::MAX_DIAS.' días. Reduce el rango de fechas.');
        }

        $infraestructura = isset($datos['infraestructura'])
            ? InfraestructuraCritica::query()->visiblePara($actor)->find($datos['infraestructura']) : null;
        if (isset($datos['infraestructura']) && ! $infraestructura) {
            throw self::error($reporte, 'La infraestructura no está disponible para tu cuenta.');
        }

        $estado = $datos['estado'] ?? null;
        if ($estado !== null && ! array_key_exists($estado, $reporte->estados())) {
            throw self::error($reporte, 'El estado no es válido para este reporte.');
        }
        $tipo = $datos['tipo'] ?? null;
        if ($tipo !== null && ! array_key_exists($tipo, $reporte->tipos())) {
            throw self::error($reporte, 'El tipo no es válido para este reporte.');
        }

        // Plan v4: cada ID se busca dentro de lo que la cuenta puede ver; uno ajeno se rechaza sin revelar nada.
        $activo = null;
        if (isset($datos['activo'])) {
            $activo = Activo::query()->visiblePara($actor)->find($datos['activo']);
            if (! $activo || ($infraestructura && (int) $activo->infraestructura_id !== $infraestructura->id)) {
                throw self::error($reporte, 'El activo no está disponible para tu cuenta o no es de la infraestructura elegida.');
            }
        }
        $tipoActivo = isset($datos['tipo_activo']) ? TipoActivo::query()->find($datos['tipo_activo']) : null;
        if (isset($datos['tipo_activo']) && ! $tipoActivo) {
            throw self::error($reporte, 'El tipo de activo no es válido.');
        }
        $tipoMantenimiento = $datos['tipo_mantenimiento'] ?? null;
        if ($tipoMantenimiento !== null && TipoMantenimiento::tryFrom($tipoMantenimiento) === null) {
            throw self::error($reporte, 'El tipo de mantenimiento no es válido.');
        }
        $ejecucion = $datos['ejecucion'] ?? null;
        if ($ejecucion !== null && ! array_key_exists($ejecucion, FiltrosReporte::EJECUCIONES)) {
            throw self::error($reporte, 'La ejecución debe ser interna o externa.');
        }
        $persona = null;
        if (isset($datos['persona'])) {
            $persona = self::personasVisibles($actor)->firstWhere('id', (int) $datos['persona']);
            if (! $persona) {
                throw self::error($reporte, 'La persona no está disponible para tu cuenta.');
            }
        }
        $empresa = isset($datos['empresa']) ? Proveedor::query()->find($datos['empresa']) : null;
        if (isset($datos['empresa']) && ! $empresa) {
            throw self::error($reporte, 'La empresa no es válida.');
        }
        $agrupacion = $datos['agrupacion'] ?? (in_array('agrupacion', $admitidos, true) ? 'dia' : null);
        if ($agrupacion !== null && ! array_key_exists($agrupacion, FiltrosReporte::AGRUPACIONES)) {
            throw self::error($reporte, 'La agrupación debe ser por día, semana o mes.');
        }

        // El proyecto se busca dentro de los que la cuenta puede ver; uno ajeno se rechaza sin revelar nada.
        $proyecto = isset($datos['proyecto']) ? ProyectoInfraestructura::query()->visiblePara($actor)->find($datos['proyecto']) : null;
        if (isset($datos['proyecto']) && ! $proyecto) {
            throw self::error($reporte, 'El proyecto no está disponible para tu cuenta.');
        }

        return new FiltrosReporte($fecha, $desde, $hasta, $infraestructura, $estado, $tipo, $activo, $tipoActivo, $tipoMantenimiento,
            $ejecucion, $persona, $empresa, $agrupacion, $proyecto);
    }

    /**
     * Personas que la cuenta puede elegir como filtro: el Administrador, cualquier operador o supervisor; el Supervisor,
     * él mismo y quienes trabajan o supervisan en sus infraestructuras; el Operador, solo él mismo.
     *
     * @return Collection<int, User>
     */
    public static function personasVisibles(User $actor): Collection
    {
        $personas = User::query()->whereIn('rol', [Rol::Operador->value, Rol::Supervisor->value])->orderBy('name')->get(['id', 'name', 'rol']);
        $rol = $actor->puedeAcceder() ? $actor->rolDefinido() : null;
        if ($rol === Rol::Administrador) {
            return $personas;
        }
        if ($rol !== Rol::Supervisor) {
            return $personas->where('id', $actor->id)->values();
        }
        $alcance = app(AlcanceInfraestructura::class);
        $mias = $alcance->visibles($actor) ?? [];

        return $personas->filter(fn (User $u) => $u->id === $actor->id || array_intersect($mias, $alcance->deTrabajo($u)) !== []
            || array_intersect($mias, $alcance->gestionadas($u)) !== [])->values();
    }

    private static function error(DefinicionReporte $reporte, string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['filtros' => $mensaje])->redirectTo(route('reportes.index', ['reporte' => $reporte->clave()]));
    }
}
