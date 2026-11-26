<?php

namespace App\Queries\Despacho;

use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Catalogo\ActividadesAplicables;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Recorrido «¿Qué va a trabajar hoy?»: proceso → subárea opcional → activo opcional → actividad o
 * descripción → acción. Es solo navegación: no persiste trabajos ni concede capacidades.
 *
 * El estado (IDs y descripción) vive en la sesión y se revalida COMPLETO en cada solicitud con los
 * contratos seleccionablesPara/ActividadesAplicables: un ID ajeno, inactivo o incoherente se descarta
 * junto con todo lo que depende de él, sin revelar su nombre. Subárea y activo usan 0 para «sin».
 */
class ContextoDespacho
{
    public const PASOS = ['proceso', 'subarea', 'activo', 'actividad', 'accion'];

    public const SIN = 0;

    /** Clave de sesión del recorrido; M5.2 la lee (y revalida) para precargar el alta de una orden. */
    public const SESION = 'despacho.contexto';

    public function __construct(private ActividadesAplicables $aplicables) {}

    /**
     * @return array{proceso: ?Proceso, subarea: ?Subarea, subareaEfectiva: ?Subarea, sinSubarea: bool, subareaOmitida: bool,
     *     activo: ?Activo, sinActivo: bool, plantilla: ?CatalogoActividad, descripcion: ?string, estado: array, descartado: bool, alcanzado: int}
     */
    public function resolver(User $actor, array $estado): array
    {
        $r = ['proceso' => null, 'subarea' => null, 'subareaEfectiva' => null, 'sinSubarea' => false, 'subareaOmitida' => false,
            'activo' => null, 'sinActivo' => false, 'plantilla' => null, 'descripcion' => null, 'estado' => [], 'descartado' => false, 'alcanzado' => 0];
        $pedido = array_filter($estado, fn ($v) => $v !== null && $v !== '');

        $proceso = isset($pedido['proceso_id']) ? $this->procesos($actor)->find($pedido['proceso_id']) : null;
        if (! $proceso) {
            $r['descartado'] = $pedido !== [];

            return $r;
        }
        $r['proceso'] = $proceso;
        $r['estado']['proceso_id'] = $proceso->id;
        $r['alcanzado'] = 1;

        // Subárea: un proceso sin subáreas activas omite el paso (se trabaja directamente sobre él).
        if (! $this->subareas($actor, $proceso)->exists()) {
            $r['subareaOmitida'] = $r['sinSubarea'] = true;
            $r['estado']['subarea_id'] = self::SIN;
        } elseif (array_key_exists('subarea_id', $pedido)) {
            if ((int) $pedido['subarea_id'] === self::SIN) {
                $r['sinSubarea'] = true;
            } elseif ($subarea = $this->subareas($actor, $proceso)->find($pedido['subarea_id'])) {
                $r['subarea'] = $subarea;
            } else {
                return $this->descartar($r);
            }
            $r['estado']['subarea_id'] = $r['subarea']?->id ?? self::SIN;
        } else {
            return $this->descartar($r, $pedido, ['activo_id', 'plantilla_id', 'descripcion']);
        }
        $r['alcanzado'] = 2;

        if (array_key_exists('activo_id', $pedido)) {
            if ((int) $pedido['activo_id'] === self::SIN) {
                $r['sinActivo'] = true;
            } elseif ($activo = $this->consultaActivos($actor, $proceso, $r['subarea'])->find($pedido['activo_id'])) {
                $r['activo'] = $activo;
            } else {
                return $this->descartar($r);
            }
            $r['estado']['activo_id'] = $r['activo']?->id ?? self::SIN;
        } else {
            return $this->descartar($r, $pedido, ['plantilla_id', 'descripcion']);
        }
        // Un activo con subárea fija ese contexto aunque se haya elegido trabajar sin subárea.
        $r['subareaEfectiva'] = $r['activo']?->subarea ?? $r['subarea'];
        $r['alcanzado'] = 3;

        if (isset($pedido['plantilla_id'])) {
            $plantilla = $this->consultaActividades($actor, $r)->find($pedido['plantilla_id']);
            if (! $plantilla) {
                return $this->descartar($r);
            }
            $r['plantilla'] = $plantilla;
            $r['estado']['plantilla_id'] = $plantilla->id;
        } elseif (isset($pedido['descripcion']) && is_string($pedido['descripcion'])) {
            $r['descripcion'] = $pedido['descripcion'];
            $r['estado']['descripcion'] = $pedido['descripcion'];
        } else {
            return $r;
        }
        $r['alcanzado'] = 4;

        return $r;
    }

    /**
     * Aplica la selección de un paso sobre el contexto vigente y devuelve el nuevo estado. Cambiar un valor
     * reinicia todo lo posterior; repetir el mismo valor conserva lo ya elegido.
     *
     * @return array{0: array, 1: string} estado nuevo y paso siguiente
     */
    public function seleccionar(User $actor, array $estado, array $datos): array
    {
        $actual = $this->resolver($actor, $estado);
        $indice = array_search($datos['paso'], self::PASOS, true);
        if ($indice > $actual['alcanzado']) {
            throw ValidationException::withMessages(['paso' => 'Completa primero los pasos anteriores.']);
        }
        $base = $actual['estado'];
        $conservar = fn (string $campo, $valor, array $posteriores) => isset($base[$campo]) && (string) $base[$campo] === (string) $valor
            ? $base : array_merge(array_diff_key($base, array_flip($posteriores)), [$campo => $valor]);

        switch ($datos['paso']) {
            case 'proceso':
                $proceso = $this->procesos($actor)->find($datos['proceso_id'])
                    ?? throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de los procesos disponibles.']);
                $nuevo = $conservar('proceso_id', $proceso->id, ['subarea_id', 'activo_id', 'plantilla_id', 'descripcion']);
                break;
            case 'subarea':
                $id = (int) $datos['subarea_id'];
                if ($id !== self::SIN && ! $this->subareas($actor, $actual['proceso'])->whereKey($id)->exists()) {
                    throw ValidationException::withMessages(['subarea_id' => 'Selecciona una de las subáreas disponibles para el proceso elegido.']);
                }
                $nuevo = $conservar('subarea_id', $id, ['activo_id', 'plantilla_id', 'descripcion']);
                break;
            case 'activo':
                $id = (int) $datos['activo_id'];
                if ($id !== self::SIN && ! $this->consultaActivos($actor, $actual['proceso'], $actual['subarea'])->whereKey($id)->exists()) {
                    throw ValidationException::withMessages(['activo_id' => 'Selecciona uno de los activos disponibles para el contexto elegido.']);
                }
                $nuevo = $conservar('activo_id', $id, ['plantilla_id', 'descripcion']);
                break;
            default:
                $base = array_diff_key($base, ['plantilla_id' => true, 'descripcion' => true]);
                if ($datos['modo'] === 'plantilla') {
                    if (! $this->consultaActividades($actor, $actual)->whereKey($datos['plantilla_id'])->exists()) {
                        throw ValidationException::withMessages(['plantilla_id' => 'Selecciona una de las actividades aplicables al contexto elegido.']);
                    }
                    $nuevo = $base + ['plantilla_id' => (int) $datos['plantilla_id']];
                } else {
                    $nuevo = $base + ['descripcion' => $datos['descripcion']];
                }
        }

        $resuelto = $this->resolver($actor, $nuevo);

        return [$resuelto['estado'], self::PASOS[$resuelto['alcanzado']]];
    }

    /** Procesos activos con asignación explícita vigente (Administrador: todos los activos). */
    public function procesos(User $actor): Builder
    {
        return Proceso::query()->seleccionablesPara($actor);
    }

    public function opcionesProcesos(User $actor): Collection
    {
        return $this->procesos($actor)
            ->withCount(['subareas as subareas_activas_count' => fn (Builder $q) => $q->where('subareas.activo', true),
                'activos as activos_disponibles_count' => fn (Builder $q) => $q->where('activos.activo', true)
                    ->where(fn (Builder $w) => $w->whereNull('activos.subarea_id')->orWhereHas('subarea', fn (Builder $s) => $s->where('subareas.activo', true)))])
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'descripcion']);
    }

    public function subareas(User $actor, Proceso $proceso): Builder
    {
        return Subarea::query()->seleccionablesPara($actor, $proceso);
    }

    public function opcionesSubareas(User $actor, Proceso $proceso): Collection
    {
        return $this->subareas($actor, $proceso)
            ->withCount(['activos as activos_disponibles_count' => fn (Builder $q) => $q->where('activos.activo', true)])
            ->orderBy('codigo')->get(['id', 'proceso_id', 'codigo', 'nombre', 'descripcion']);
    }

    /** Activos habilitados del proceso (y de la subárea elegida). Incluye averiados: no se filtra por estado técnico. */
    public function consultaActivos(User $actor, Proceso $proceso, ?Subarea $subarea): Builder
    {
        return Activo::query()->seleccionablesPara($actor, $proceso, $subarea)->with(['tipo:id,codigo,nombre', 'subarea:id,codigo,nombre']);
    }

    public function opcionesActivos(User $actor, array $contexto, ?string $buscar): LengthAwarePaginator
    {
        return $this->consultaActivos($actor, $contexto['proceso'], $contexto['subarea'])
            ->when($buscar, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereLike('activos.codigo', '%'.$buscar.'%')
                ->orWhereLike('activos.nombre', '%'.$buscar.'%')))
            ->orderBy('codigo')->paginate(12, ['*'], 'activos')->withQueryString();
    }

    /** Plantillas aplicables (contrato F1.3): activas, con reglas vigentes acumuladas y sin duplicados. */
    public function consultaActividades(User $actor, array $contexto): Builder
    {
        return $this->aplicables->seleccionables($actor, $contexto['proceso'], $contexto['subarea'], $contexto['activo']);
    }

    public function opcionesActividades(User $actor, array $contexto): Collection
    {
        return $this->consultaActividades($actor, $contexto)
            ->with(['versionActual' => fn ($q) => $q->withCount('criterios'),
                'aplicaciones' => fn ($q) => ActividadesAplicables::reglasVigentes($q, $contexto['proceso'], $contexto['subarea'], $contexto['activo'])])
            ->orderBy('codigo')->get();
    }

    /**
     * Acciones del contexto. Registro (M5.2): abre el formulario de alta con el contexto precargado, solo
     * si la política de creación lo autoriza; nada se crea hasta confirmar ese formulario. Las disponibles
     * son consultas a pantallas existentes y solo aparecen si la política correspondiente las autoriza; las
     * futuras se muestran deshabilitadas, sin destino.
     *
     * @return array{registro: list<array{texto: string, detalle: string, url: string}>, disponibles: list<array{texto: string, detalle: string, url: string}>, futuras: list<array{texto: string, modulo: string}>}
     */
    public function acciones(User $actor, array $contexto): array
    {
        $registro = [];
        if ($actor->can('create', Operacion::class)) {
            $registro[] = ['texto' => 'Crear orden de trabajo', 'url' => route('operaciones.create', ['desde' => 'despacho']),
                'detalle' => 'Abre el formulario con este contexto precargado. La orden se registra solo cuando confirmes el formulario.'];
            // M6.4: misma autorización que crear órdenes; el formulario correctivo revalida el contexto en el servidor.
            $registro[] = ['texto' => 'Registrar mantenimiento correctivo', 'url' => route('correctivos.create', ['desde' => 'despacho']),
                'detalle' => 'Reporta una falla en este contexto y crea su orden en borrador al confirmar el formulario.'];
        }
        if ($actor->can('create', Proyecto::class)) {
            // M8.1: misma revalidación del contexto en el servidor; no crea contratistas, contratos ni autorizaciones.
            $registro[] = ['texto' => 'Crear proyecto', 'url' => route('proyectos.create', ['desde' => 'despacho']),
                'detalle' => 'Registra un proyecto con este contexto y crea su orden central en borrador al confirmar el formulario.'];
        }
        if ($actor->can('create', Ticket::class)) {
            $registro[] = ['texto' => 'Reportar ticket', 'url' => route('tickets.create', ['desde' => 'despacho']),
                'detalle' => 'Abre un reporte de falla o solicitud con este contexto precargado; no crea una orden de trabajo.'];
        }
        $disponibles = [];
        $agregar = function (bool $permitido, string $texto, string $detalle, string $url) use (&$disponibles) {
            if ($permitido) {
                $disponibles[] = compact('texto', 'detalle', 'url');
            }
        };
        $proceso = $contexto['proceso'];
        $agregar($actor->can('view', $proceso), 'Consultar proceso', $proceso->codigo.' · '.$proceso->nombre, route('procesos.show', $proceso));
        if ($subarea = $contexto['subareaEfectiva']) {
            $subarea->setRelation('proceso', $proceso);
            $agregar($actor->can('view', $subarea), 'Consultar subárea', $subarea->codigo.' · '.$subarea->nombre,
                route('procesos.subareas.show', [$proceso, $subarea]));
        }
        if ($activo = $contexto['activo']) {
            $agregar($actor->can('view', $activo), 'Consultar ficha del activo', $activo->codigo.' · '.$activo->nombre, route('activos.show', $activo));
            $agregar($actor->can('verHistorial', $activo), 'Consultar historial de cambios del activo', 'Registro de auditoría de la ficha (no es el historial técnico).',
                route('activos.show', $activo).'#historial-titulo');
        }
        if ($plantilla = $contexto['plantilla']) {
            $agregar($actor->can('view', $plantilla), 'Consultar actividad de catálogo', $plantilla->codigo.' · '.$plantilla->versionActual->nombre,
                route('catalogo.show', $plantilla));
        }
        $agregar($actor->can('verHistorial', $proceso), 'Consultar historial de cambios del proceso', 'Registro de auditoría del proceso y sus subáreas.',
            route('procesos.show', $proceso).'#historial-titulo');

        return ['registro' => $registro, 'disponibles' => $disponibles, 'futuras' => [
            ['texto' => 'Planificar mantenimiento preventivo', 'modulo' => 'M6 — Mantenimientos'],
            ['texto' => 'Consultar historial técnico completo', 'modulo' => 'M5/M6 — historial de trabajos'],
        ]];
    }

    /** Conserva lo válido y descarta el resto, marcando el aviso si se pidió algo que ya no es válido. */
    private function descartar(array $r, array $pedido = [], array $posteriores = []): array
    {
        $r['descartado'] = $pedido === [] || array_intersect_key($pedido, array_flip($posteriores)) !== [];

        return $r;
    }
}
