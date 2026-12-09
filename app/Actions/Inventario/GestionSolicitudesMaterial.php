<?php

namespace App\Actions\Inventario;

use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\EstadoSolicitudMaterial;
use App\Enums\Rol;
use App\Models\EventoMantenimiento;
use App\Models\LineaSolicitudMaterial;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\ProyectoInfraestructura;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Solicitudes de materiales (versión reducida): el operador las pide desde su tarea; el Supervisor del mantenimiento
 * autoriza total o parcialmente (o rechaza) y entrega, lo que sale del inventario como consumo del mantenimiento
 * (lotes FEFO disponibles); el operador registra lo consumido y devuelve el sobrante, que vuelve a sus lotes.
 */
class GestionSolicitudesMaterial
{
    public function __construct(private RegistrarMovimientoMaterial $inventario, private RegistrarEnvioUnico $envios) {}

    /** @param list<array{material_id: mixed, cantidad: mixed}> $lineas */
    public function solicitar(User $actor, TareaTrabajo $tarea, array $lineas, ?string $motivo, string $token): SolicitudMaterial
    {
        return $this->envios->ejecutar(SolicitudMaterial::class, $actor, $token, fn () => DB::transaction(function () use ($actor, $tarea, $lineas, $motivo, $token) {
            $tarea = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $mantenimiento = $tarea->mantenimiento_id ? Mantenimiento::query()->with('activo')->find($tarea->mantenimiento_id) : null;
            // Plan v4: también desde una tarea de un proyecto de infraestructura en ejecución.
            $proyecto = $tarea->proyecto_infraestructura_id ? ProyectoInfraestructura::query()->find($tarea->proyecto_infraestructura_id) : null;
            if ($actor->rolDefinido() !== Rol::Operador || ! $tarea->asignadaA($actor) || ($mantenimiento === null && $proyecto === null)) {
                throw ValidationException::withMessages(['solicitud' => 'Solo el operador de la tarea pide materiales desde ella.']);
            }
            if ($mantenimiento !== null && ! $mantenimiento->estado->admiteAvance()) {
                throw ValidationException::withMessages(['solicitud' => 'El mantenimiento debe estar aprobado o en ejecución para pedir materiales.']);
            }
            if ($proyecto !== null && $proyecto->estado !== EstadoProyectoInfraestructura::EnEjecucion) {
                throw ValidationException::withMessages(['solicitud' => 'El proyecto debe estar en ejecución para pedir materiales.']);
            }
            $inventarios = $mantenimiento !== null ? [$mantenimiento->infraestructuraId()] : self::inventariosDeProyecto($proyecto);
            $limpias = [];
            $origen = null;
            foreach ($lineas as $i => $linea) {
                $cantidad = Dinero::cantidad($linea['cantidad'] ?? null);
                if (($linea['material_id'] ?? '') === '' && ($linea['cantidad'] ?? '') === '') {
                    continue;
                }
                if ($cantidad === null || ! Cantidades::mayorQue($cantidad, 0)) {
                    throw ValidationException::withMessages(["lineas.{$i}.cantidad" => 'Indica una cantidad mayor que cero (hasta 3 decimales).']);
                }
                $material = Material::query()->whereKey((int) ($linea['material_id'] ?? 0))->where('activo', true)
                    ->whereIn('infraestructura_id', array_filter($inventarios) ?: [0])->first();
                if (! $material || isset($limpias[$material->id])) {
                    throw ValidationException::withMessages(["lineas.{$i}.material_id" => 'Elige materiales distintos del inventario de este trabajo.']);
                }
                // Un solo inventario de origen por solicitud (en proyectos de infraestructura nueva puede haber varios a elegir).
                $origen ??= (int) $material->infraestructura_id;
                if ((int) $material->infraestructura_id !== $origen) {
                    throw ValidationException::withMessages(["lineas.{$i}.material_id" => 'Todos los materiales de una solicitud salen del mismo inventario.']);
                }
                $limpias[$material->id] = $cantidad;
            }
            if ($limpias === []) {
                throw ValidationException::withMessages(['lineas' => 'Agrega al menos un material.']);
            }
            $solicitud = (new SolicitudMaterial)->forceFill(['tarea_trabajo_id' => $tarea->id, 'mantenimiento_id' => $mantenimiento?->id,
                'proyecto_infraestructura_id' => $proyecto?->id,
                'infraestructura_origen_id' => $proyecto !== null && $proyecto->infraestructura_id === null ? $origen : null,
                'solicitado_por_id' => $actor->id, 'estado' => EstadoSolicitudMaterial::Solicitada,
                'motivo' => $motivo !== null && trim($motivo) !== '' ? trim($motivo) : null, 'token_envio' => $token]);
            $solicitud->save();
            $solicitud->forceFill(['codigo' => sprintf('SMT-%06d', $solicitud->id)])->save();
            foreach ($limpias as $materialId => $cantidad) {
                (new LineaSolicitudMaterial)->forceFill(['solicitud_material_id' => $solicitud->id, 'material_id' => $materialId,
                    'cantidad_solicitada' => $cantidad])->save();
            }
            $this->evento($actor, $solicitud, 'materiales.solicitados', count($limpias).' material(es)');

            return $solicitud;
        }));
    }

    /**
     * El Supervisor autoriza cada línea por una cantidad entre cero y lo pedido. Todo en cero rechaza (con motivo).
     *
     * @param  array<int|string, mixed>  $autorizadas  linea_id => cantidad
     */
    public function decidir(User $actor, SolicitudMaterial $solicitud, array $autorizadas, ?string $motivoRechazo): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud, $autorizadas, $motivoRechazo) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Solicitada], 'Esta solicitud ya fue decidida.');
            Gate::forUser($actor)->authorize('decidir', $actual);
            $completa = true;
            $alguna = false;
            foreach ($actual->lineas()->lockForUpdate()->get() as $linea) {
                $valor = $autorizadas[$linea->id] ?? '0';
                $cantidad = $valor === '' || $valor === null ? '0.000' : (in_array(trim((string) $valor), ['0', '0.0', '0.00', '0.000'], true) ? '0.000' : Dinero::cantidad($valor));
                if ($cantidad === null || Cantidades::mayorQue($cantidad, $linea->cantidad_solicitada)) {
                    throw ValidationException::withMessages(["autorizadas.{$linea->id}" => 'Autoriza entre cero y lo solicitado.']);
                }
                $completa = $completa && ! Cantidades::mayorQue($linea->cantidad_solicitada, $cantidad);
                $alguna = $alguna || Cantidades::mayorQue($cantidad, 0);
                $linea->forceFill(['cantidad_autorizada' => $cantidad])->save();
            }
            $motivoRechazo = $motivoRechazo !== null && trim($motivoRechazo) !== '' ? trim($motivoRechazo) : null;
            if (! $alguna && $motivoRechazo === null) {
                throw ValidationException::withMessages(['motivo_rechazo' => 'Para rechazar la solicitud indica el motivo.']);
            }
            $estado = ! $alguna ? EstadoSolicitudMaterial::Rechazada : ($completa ? EstadoSolicitudMaterial::Autorizada : EstadoSolicitudMaterial::AutorizadaParcial);
            $actual->forceFill(['estado' => $estado, 'decidido_por_id' => $actor->id, 'decidido_at' => now(),
                'motivo_rechazo' => $estado === EstadoSolicitudMaterial::Rechazada ? $motivoRechazo : null])->save();
            $this->evento($actor, $actual, 'materiales.'.$estado->value, $estado === EstadoSolicitudMaterial::Rechazada ? $motivoRechazo : null);

            return $actual;
        });
    }

    /** Entrega lo autorizado: sale del inventario como consumo del mantenimiento. Sin existencia, nada se entrega. */
    public function entregar(User $actor, SolicitudMaterial $solicitud): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Autorizada, EstadoSolicitudMaterial::AutorizadaParcial], 'Solo se entrega una solicitud autorizada.');
            Gate::forUser($actor)->authorize('decidir', $actual);
            $contexto = self::contextoDe($actual);
            foreach ($actual->lineas()->with('material')->lockForUpdate()->get() as $linea) {
                if (! Cantidades::mayorQue($linea->cantidad_autorizada, 0)) {
                    continue;
                }
                try {
                    $this->inventario->consumo($actor, $linea->material, $contexto, ['cantidad' => (string) $linea->cantidad_autorizada,
                        'token_envio' => (string) Str::uuid(), 'referencia' => $actual->codigo], $actual->infraestructura_origen_id);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['entrega' => 'No hay existencia disponible de '.$linea->material->codigo
                        .' para entregar lo autorizado. Gestiona una compra o pide una transferencia. ('.collect($e->errors())->flatten()->first().')']);
                }
                $linea->forceFill(['cantidad_entregada' => $linea->cantidad_autorizada])->save();
            }
            $actual->forceFill(['estado' => EstadoSolicitudMaterial::Entregada, 'entregado_por_id' => $actor->id, 'entregado_at' => now()])->save();
            $this->evento($actor, $actual, 'materiales.entregados', null);

            return $actual;
        });
    }

    /**
     * El operador cierra la solicitud indicando, por línea, lo consumido y lo devuelto (que debe sumar lo entregado).
     * Lo devuelto vuelve al inventario y a sus lotes.
     *
     * @param  array<int|string, mixed>  $consumidas  linea_id => cantidad
     */
    public function registrarUso(User $actor, SolicitudMaterial $solicitud, array $consumidas): SolicitudMaterial
    {
        return DB::transaction(function () use ($actor, $solicitud, $consumidas) {
            $actual = $this->bloquear($solicitud, [EstadoSolicitudMaterial::Entregada], 'Solo se registra el uso de una solicitud entregada.');
            Gate::forUser($actor)->authorize('registrarUso', $actual);
            $contexto = self::contextoDe($actual);
            foreach ($actual->lineas()->with('material')->lockForUpdate()->get() as $linea) {
                if (! Cantidades::mayorQue($linea->cantidad_entregada, 0)) {
                    continue;
                }
                $valor = trim((string) ($consumidas[$linea->id] ?? ''));
                $consumida = preg_match('/^0(\.0{1,3})?$/', $valor) ? '0.000' : Dinero::cantidad($valor);
                if ($consumida === null || Cantidades::mayorQue($consumida, $linea->cantidad_entregada)) {
                    throw ValidationException::withMessages(["consumidas.{$linea->id}" => 'Indica lo consumido, entre cero y lo entregado.']);
                }
                $devuelta = Cantidades::restar($linea->cantidad_entregada, $consumida);
                if (Cantidades::mayorQue($devuelta, 0)) {
                    // En proyectos la devolución la registra el sistema a nombre del Supervisor que entregó (él mueve el inventario).
                    $quien = $contexto instanceof ProyectoInfraestructura ? User::query()->findOrFail($contexto->supervisor_id) : $actor;
                    $this->inventario->devolucion($quien, $linea->material, $contexto, ['cantidad' => $devuelta,
                        'token_envio' => (string) Str::uuid(), 'referencia' => $actual->codigo], $actual->infraestructura_origen_id);
                }
                $linea->forceFill(['cantidad_consumida' => $consumida, 'cantidad_devuelta' => $devuelta])->save();
            }
            $actual->forceFill(['estado' => EstadoSolicitudMaterial::Cerrada, 'cerrado_at' => now()])->save();
            $this->evento($actor, $actual, 'materiales.cerrados', null);

            return $actual;
        });
    }

    /** @param list<EstadoSolicitudMaterial> $estados */
    private function bloquear(SolicitudMaterial $solicitud, array $estados, string $mensaje): SolicitudMaterial
    {
        // Mantenimiento (o proyecto) antes que la solicitud (mismo orden que el resto de escrituras del contexto).
        if ($solicitud->mantenimiento_id !== null) {
            Mantenimiento::query()->whereKey($solicitud->mantenimiento_id)->lockForUpdate()->first();
        } else {
            ProyectoInfraestructura::query()->whereKey($solicitud->proyecto_infraestructura_id)->lockForUpdate()->first();
        }
        $actual = SolicitudMaterial::query()->lockForUpdate()->findOrFail($solicitud->id);
        if (! in_array($actual->estado, $estados, true)) {
            throw ValidationException::withMessages(['solicitud' => $mensaje]);
        }

        return $actual;
    }

    /**
     * C-2: al finalizar un mantenimiento o cerrar un proyecto, lo entregado que no se registró como consumido vuelve al
     * inventario (a sus lotes) y la solicitud se cierra; lo pedido sin entregar se cierra sin mover inventario. Va en la
     * transacción del cierre (ya autorizado). @return int solicitudes cerradas
     */
    public function cerrarAlFinalizar(User $actor, Mantenimiento|ProyectoInfraestructura $contexto): int
    {
        $columna = $contexto instanceof Mantenimiento ? 'mantenimiento_id' : 'proyecto_infraestructura_id';
        $cerradas = 0;
        $abiertas = SolicitudMaterial::query()->where($columna, $contexto->getKey())
            ->whereIn('estado', [EstadoSolicitudMaterial::Solicitada->value, EstadoSolicitudMaterial::Autorizada->value,
                EstadoSolicitudMaterial::AutorizadaParcial->value, EstadoSolicitudMaterial::Entregada->value])
            ->lockForUpdate()->orderBy('id')->get();
        foreach ($abiertas as $solicitud) {
            if ($solicitud->estado === EstadoSolicitudMaterial::Entregada) {
                foreach ($solicitud->lineas()->with('material')->lockForUpdate()->get() as $linea) {
                    $devuelta = Cantidades::restar($linea->cantidad_entregada, Cantidades::sumar($linea->cantidad_consumida, $linea->cantidad_devuelta));
                    if (Cantidades::mayorQue($devuelta, 0)) {
                        $this->inventario->devolucion($actor, $linea->material, $contexto, ['cantidad' => $devuelta,
                            'token_envio' => (string) Str::uuid(), 'referencia' => $solicitud->codigo], $solicitud->infraestructura_origen_id, true);
                        $linea->forceFill(['cantidad_devuelta' => Cantidades::sumar($linea->cantidad_devuelta, $devuelta)])->save();
                    }
                }
                $solicitud->forceFill(['estado' => EstadoSolicitudMaterial::Cerrada, 'cerrado_at' => now()])->save();
                $this->evento($actor, $solicitud, 'materiales.cerrados', 'Cierre automático al finalizar: lo no usado volvió al inventario.');
            } else {
                $solicitud->forceFill(['estado' => EstadoSolicitudMaterial::Rechazada, 'decidido_por_id' => $actor->id, 'decidido_at' => now(),
                    'motivo_rechazo' => 'Cerrada sin entregar al finalizar el trabajo.'])->save();
                $this->evento($actor, $solicitud, 'materiales.rechazada', 'Cerrada sin entregar al finalizar el trabajo.');
            }
            $cerradas++;
        }

        return $cerradas;
    }

    /** Mantenimiento o proyecto de la solicitud. */
    private static function contextoDe(SolicitudMaterial $solicitud): Mantenimiento|ProyectoInfraestructura
    {
        return $solicitud->mantenimiento_id !== null
            ? Mantenimiento::query()->findOrFail($solicitud->mantenimiento_id)
            : ProyectoInfraestructura::query()->findOrFail($solicitud->proyecto_infraestructura_id);
    }

    /**
     * Inventarios de los que un proyecto toma materiales: el de su infraestructura o, si es de infraestructura nueva, los
     * de las infraestructuras que gestiona su Supervisor (se elige uno por solicitud). @return list<int>
     */
    public static function inventariosDeProyecto(ProyectoInfraestructura $proyecto): array
    {
        if ($proyecto->infraestructura_id !== null) {
            return [(int) $proyecto->infraestructura_id];
        }
        $supervisor = User::query()->find($proyecto->supervisor_id);

        return $supervisor ? array_values(array_map('intval', app(AlcanceInfraestructura::class)->gestionadas($supervisor))) : [];
    }

    private function evento(User $actor, SolicitudMaterial $solicitud, string $accion, ?string $detalle): void
    {
        EventoMantenimiento::registrar($actor, $accion, $solicitud->codigo.($detalle ? ' — '.$detalle : ''),
            ['mantenimiento_id' => $solicitud->mantenimiento_id, 'tarea_trabajo_id' => $solicitud->tarea_trabajo_id]);
    }
}
