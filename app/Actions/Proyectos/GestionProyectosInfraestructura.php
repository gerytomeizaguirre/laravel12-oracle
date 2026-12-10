<?php

namespace App\Actions\Proyectos;

use App\Actions\Inventario\GestionSolicitudesMaterial;
use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoProyectoInfraestructura as Estado;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Proyectos de infraestructura (versión reducida).
 *
 * - Infraestructura nueva: los crea el Administrador, que designa al Supervisor; el presupuesto sale del institucional
 *   y lo asigna el Administrador; los recibe el Administrador y, al cerrar, la infraestructura queda
 *   incorporada con su Supervisor y el saldo vuelve al presupuesto institucional.
 * - Dentro de una existente: los crea y recibe su Supervisor, con el presupuesto anual de esa infraestructura.
 * - Interno, externo o híbrido: cada tarea indica si la hace personal propio o un contratista. Un proyecto externo o
 *   híbrido puede tener varios contratistas, cada uno con su contrato, registrados antes de ejecutarse.
 */
class GestionProyectosInfraestructura
{
    public function __construct(private AlcanceInfraestructura $alcance, private EstadoCuentaInfraestructura $cuentas) {}

    public function crear(User $actor, array $datos): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $datos) {
            $alcance = $datos['alcance'] ?? null;
            $modalidad = $datos['modalidad'] ?? null;
            if (! array_key_exists((string) $modalidad, ProyectoInfraestructura::MODALIDADES)) {
                throw ValidationException::withMessages(['modalidad' => 'Elige si el proyecto es interno, externo o híbrido.']);
            }
            $base = ['codigo' => null, 'nombre' => $this->texto($datos['nombre'] ?? null, 'nombre', 5, 150), 'descripcion' => $datos['descripcion'] ?? null,
                'modalidad' => $modalidad, 'estado' => Estado::Creado, 'creado_por_id' => $actor->id];
            $inicial = $this->contrato($datos);
            if ($alcance === ProyectoInfraestructura::NUEVA) {
                if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Administrador) {
                    throw ValidationException::withMessages(['alcance' => 'Un proyecto de infraestructura nueva lo crea el Administrador.']);
                }
                $supervisor = User::query()->whereKey((int) ($datos['supervisor_id'] ?? 0))->where('activo', true)->where('rol', Rol::Supervisor->value)
                    ->first() ?? throw ValidationException::withMessages(['supervisor_id' => 'Designa un Supervisor activo.']);
                $codigo = mb_strtoupper($this->texto($datos['nueva_codigo'] ?? null, 'nueva_codigo', 2, 30));
                if (InfraestructuraCritica::query()->where('codigo', $codigo)->exists() || ProyectoInfraestructura::query()->where('nueva_codigo', $codigo)
                    ->whereNotIn('estado', [Estado::Cancelado->value])->exists()) {
                    throw ValidationException::withMessages(['nueva_codigo' => 'Ese código de infraestructura ya existe o está reservado por otro proyecto.']);
                }
                $criticidad = Criticidad::tryFrom((string) ($datos['nueva_criticidad'] ?? '')) ?? throw ValidationException::withMessages(['nueva_criticidad' => 'Indica la criticidad.']);
                $proyecto = (new ProyectoInfraestructura)->forceFill($base + ['alcance' => $alcance, 'nueva_codigo' => $codigo,
                    'nueva_nombre' => $this->texto($datos['nueva_nombre'] ?? null, 'nueva_nombre', 3, 150), 'nueva_criticidad' => $criticidad->value,
                    'supervisor_id' => $supervisor->id]);
            } elseif ($alcance === ProyectoInfraestructura::EXISTENTE) {
                $infraestructura = (int) ($datos['infraestructura_id'] ?? 0);
                if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Supervisor || ! $this->alcance->gestiona($actor, $infraestructura)) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'Un proyecto dentro de una infraestructura lo crea su Supervisor en funciones.']);
                }
                $proyecto = (new ProyectoInfraestructura)->forceFill($base + ['alcance' => $alcance, 'infraestructura_id' => $infraestructura,
                    'supervisor_id' => $actor->id]);
            } else {
                throw ValidationException::withMessages(['alcance' => 'Elige si el proyecto crea una infraestructura nueva o es dentro de una existente.']);
            }
            $proyecto->save();
            $proyecto->forceFill(['codigo' => sprintf('PRY-%05d', $proyecto->id)])->save();
            // El contratista que se indique al crear es el primero de la lista; luego se agregan más desde la ficha.
            if ($inicial['contratista_id'] !== null && $modalidad !== 'interna') {
                $proyecto->contratistas()->attach($inicial['contratista_id'], ['contrato' => $inicial['contrato'], 'registrado_por_id' => $actor->id]);
            }

            return $proyecto;
        });
    }

    /** Presupuesto: del institucional (financiero, infraestructura nueva) o del anual de la infraestructura (su Supervisor). */
    public function asignarPresupuesto(User $actor, ProyectoInfraestructura $proyecto, PresupuestoAnual $presupuesto, mixed $monto): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto, $presupuesto, $monto) {
            $p = $this->bloquear($proyecto, [Estado::Creado, Estado::EnPlanificacion]);
            $importe = Dinero::monto(is_string($monto) ? trim($monto) : null) ?? throw ValidationException::withMessages(['monto' => 'Indica el presupuesto del proyecto.']);
            if ($presupuesto->estado !== 'abierto') {
                throw ValidationException::withMessages(['presupuesto_anual_id' => 'El ejercicio está en cierre o cerrado.']);
            }
            $anterior = $p->presupuesto_anual_id === $presupuesto->id ? PresupuestoAnual::centavos($p->presupuesto_monto ?? 0) : 0;
            if ($p->esNueva()) {
                if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Administrador) {
                    throw ValidationException::withMessages(['monto' => 'El presupuesto de una infraestructura nueva lo asigna el Administrador.']);
                }
                if (PresupuestoAnual::centavos($importe) - $anterior > $this->cuentas->sinDistribuir($presupuesto)) {
                    throw ValidationException::withMessages(['monto' => 'Supera el presupuesto institucional sin distribuir.']);
                }
            } else {
                if ((int) $p->supervisor_id !== $actor->id) {
                    throw ValidationException::withMessages(['monto' => 'El presupuesto lo asigna el Supervisor de la infraestructura.']);
                }
                if (PresupuestoAnual::centavos($importe) - $anterior > $this->cuentas->calcular($presupuesto, (int) $p->infraestructura_id)['disponible']) {
                    throw ValidationException::withMessages(['monto' => 'Supera el disponible de la infraestructura.']);
                }
            }
            $p->forceFill(['presupuesto_anual_id' => $presupuesto->id, 'presupuesto_monto' => $importe])->save();

            return $p;
        });
    }

    public function planificar(User $actor, ProyectoInfraestructura $proyecto): ProyectoInfraestructura
    {
        return $this->transicion($actor, $proyecto, [Estado::Creado], Estado::EnPlanificacion);
    }

    public function crearTarea(User $actor, ProyectoInfraestructura $proyecto, array $datos): TareaTrabajo
    {
        return DB::transaction(function () use ($actor, $proyecto, $datos) {
            $p = $this->bloquear($proyecto, [Estado::Creado, Estado::EnPlanificacion, Estado::EnEjecucion]);
            $this->exigirSupervisor($actor, $p);
            $ejecutor = ($datos['ejecutor'] ?? 'propio') === 'contratista' ? 'contratista' : 'propio';
            if (($p->modalidad === 'interna' && $ejecutor === 'contratista') || ($p->modalidad === 'externa' && $ejecutor === 'propio')) {
                throw ValidationException::withMessages(['ejecutor' => 'Un proyecto '.($p->modalidad === 'interna' ? 'interno solo tiene tareas de personal propio.' : 'externo solo tiene tareas de contratista.')]);
            }
            $contratista = null;
            if ($ejecutor === 'contratista') {
                $contratista = $p->contratistas()->whereKey((int) ($datos['contratista_id'] ?? 0))->first()
                    ?? throw ValidationException::withMessages(['contratista_id' => 'Indica uno de los contratistas del proyecto (agrégalo antes en «Contratistas y contratos»).']);
                $responsable = $actor;
            } else {
                // Ajuste del asesor: la tarea la ejecuta un operador; solo él registra su avance.
                $responsable = User::query()->whereKey((int) ($datos['responsable_id'] ?? 0))->where('activo', true)
                    ->where('rol', Rol::Operador->value)->first();
                $apto = $responsable && ($p->esNueva() || in_array((int) $p->infraestructura_id, $this->alcance->deTrabajo($responsable), true));
                if (! $apto) {
                    throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser un operador de la infraestructura.']);
                }
            }
            $fecha = is_string($datos['fecha_prevista'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $datos['fecha_prevista']) ? $datos['fecha_prevista']
                : throw ValidationException::withMessages(['fecha_prevista' => 'Indica la fecha prevista.']);
            GestionMantenimientos::exigirFechaFutura($fecha, 'fecha_prevista');
            $tarea = (new TareaTrabajo)->forceFill(['proyecto_infraestructura_id' => $p->id, 'descripcion' => $this->texto($datos['descripcion'] ?? null, 'descripcion', 3, 255),
                'responsable_id' => $responsable->id, 'fecha_prevista' => $fecha, 'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $actor->id,
                'ejecutor' => $ejecutor, 'contratista_id' => $contratista?->id,
                // Plan v4: lo que cobra el contratista por la tarea (opcional; se puede registrar después).
                'costo_contratacion' => $ejecutor === 'contratista' && isset($datos['costo_contratacion']) && trim((string) $datos['costo_contratacion']) !== ''
                    ? GestionTareasTrabajo::monto((string) $datos['costo_contratacion']) : null]);
            $tarea->save();
            EventoMantenimiento::registrar($actor, 'tarea.creada', $tarea->descripcion.' · '.$p->codigo, ['tarea_trabajo_id' => $tarea->id]);

            return $tarea;
        });
    }

    public function iniciar(User $actor, ProyectoInfraestructura $proyecto): ProyectoInfraestructura
    {
        return $this->transicion($actor, $proyecto, [Estado::EnPlanificacion], Estado::EnEjecucion, function (ProyectoInfraestructura $p) {
            if (! $p->tareas()->exists()) {
                throw ValidationException::withMessages(['estado' => 'Define al menos una tarea antes de iniciar la ejecución.']);
            }
            if ($p->presupuesto_monto === null) {
                throw ValidationException::withMessages(['estado' => 'Asigna el presupuesto del proyecto antes de ejecutarlo.']);
            }
            if ($p->modalidad !== 'interna') {
                $contratistas = $p->contratistas()->get();
                if ($contratistas->isEmpty()) {
                    throw ValidationException::withMessages(['estado' => 'Un proyecto externo o híbrido registra al menos un contratista con su contrato antes de ejecutarse.']);
                }
                $sinContrato = $contratistas->filter(fn (Proveedor $c) => blank($c->pivot->contrato))->pluck('razon_social');
                if ($sinContrato->isNotEmpty()) {
                    throw ValidationException::withMessages(['estado' => 'Falta el contrato de: '.$sinContrato->join(', ').'.']);
                }
            }
        });
    }

    /** Agrega un contratista al proyecto o actualiza su número de contrato. */
    public function guardarContratista(User $actor, ProyectoInfraestructura $proyecto, array $datos): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto, $datos) {
            $p = $this->bloquear($proyecto, [Estado::Creado, Estado::EnPlanificacion, Estado::EnEjecucion]);
            $this->exigirSupervisor($actor, $p);
            if ($p->modalidad === 'interna') {
                throw ValidationException::withMessages(['contratista_id' => 'Un proyecto interno no tiene contratistas.']);
            }
            $contratista = Proveedor::query()->contratistas()->where('activo', true)->find((int) ($datos['contratista_id'] ?? 0))
                ?? throw ValidationException::withMessages(['contratista_id' => 'Elige un contratista activo.']);
            $contrato = is_string($datos['contrato'] ?? null) && trim($datos['contrato']) !== '' ? mb_substr(trim($datos['contrato']), 0, 150) : null;
            if ($p->contratistas()->whereKey($contratista->id)->exists()) {
                $p->contratistas()->updateExistingPivot($contratista->id, ['contrato' => $contrato]);
                $accion = 'Contrato actualizado';
            } else {
                $p->contratistas()->attach($contratista->id, ['contrato' => $contrato, 'registrado_por_id' => $actor->id]);
                $accion = 'Contratista agregado';
            }
            app(RegistrarAuditoria::class)->registrarProveedor($accion === 'Contratista agregado' ? 'proveedor.asignado_proyecto' : 'proveedor.contrato_proyecto',
                $contratista, $actor, ['proyecto', 'contrato'], ['proyecto_infraestructura_id' => $p->id]);

            return $p;
        });
    }

    /** Quita un contratista que todavía no tiene tareas en el proyecto. */
    public function quitarContratista(User $actor, ProyectoInfraestructura $proyecto, Proveedor $contratista): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto, $contratista) {
            $p = $this->bloquear($proyecto, [Estado::Creado, Estado::EnPlanificacion, Estado::EnEjecucion]);
            $this->exigirSupervisor($actor, $p);
            if ($p->tareas()->where('contratista_id', $contratista->id)->exists()) {
                throw ValidationException::withMessages(['contratista_id' => 'No se puede quitar: el contratista tiene tareas en el proyecto.']);
            }
            $p->contratistas()->detach($contratista->id);
            app(RegistrarAuditoria::class)->registrarProveedor('proveedor.retirado_proyecto', $contratista, $actor, ['proyecto'], ['proyecto_infraestructura_id' => $p->id]);

            return $p;
        });
    }

    public function enviarARecepcion(User $actor, ProyectoInfraestructura $proyecto): ProyectoInfraestructura
    {
        return $this->transicion($actor, $proyecto, [Estado::EnEjecucion], Estado::EnRecepcion, function (ProyectoInfraestructura $p) {
            $pendientes = $p->tareas()->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->count();
            if ($pendientes > 0) {
                throw ValidationException::withMessages(['estado' => "Hay {$pendientes} tarea(s) sin completar."]);
            }
        });
    }

    /** Recepción: el Administrador (infraestructura nueva) o el Supervisor (existente). La nueva queda incorporada. */
    public function recibir(User $actor, ProyectoInfraestructura $proyecto): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto) {
            $p = $this->bloquear($proyecto, [Estado::EnRecepcion]);
            if ($p->esNueva() ? $actor->rolDefinido() !== Rol::Administrador : (int) $p->supervisor_id !== $actor->id) {
                throw ValidationException::withMessages(['estado' => $p->esNueva() ? 'La infraestructura nueva la recibe el Administrador.' : 'El proyecto lo recibe el Supervisor de la infraestructura.']);
            }
            if ($p->esNueva()) {
                $infraestructura = (new InfraestructuraCritica)->forceFill(['codigo' => $p->nueva_codigo, 'nombre' => $p->nueva_nombre,
                    'criticidad' => $p->nueva_criticidad, 'estado' => EstadoInfraestructura::Operativa, 'creado_por_id' => $actor->id]);
                $infraestructura->save();
                // El Supervisor del proyecto queda como primer Supervisor de la infraestructura nueva.
                $infraestructura->supervisores()->attach($p->supervisor_id, ['asignado_por_id' => $actor->id]);
                $p->forceFill(['infraestructura_id' => $infraestructura->id]);
            }
            // Solo el presupuesto no ejecutado (presupuesto - costo real) vuelve a su origen (institucional o de la infraestructura).
            $p->forceFill(['estado' => Estado::Cerrado, 'cerrado_por_id' => $actor->id, 'cerrado_at' => now(), 'saldo_devuelto' => self::saldoNoEjecutado($p)])->save();
            app(GestionSolicitudesMaterial::class)->cerrarAlFinalizar($actor, $p); // C-2

            return $p;
        });
    }

    public function cancelar(User $actor, ProyectoInfraestructura $proyecto, mixed $motivo): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto, $motivo) {
            $p = $this->bloquear($proyecto, [Estado::Creado, Estado::EnPlanificacion, Estado::EnEjecucion, Estado::EnRecepcion]);
            if ($p->esNueva() ? $actor->rolDefinido() !== Rol::Administrador : (int) $p->supervisor_id !== $actor->id) {
                throw ValidationException::withMessages(['estado' => 'Cancela el proyecto quien lo creó (Administrador o Supervisor de la infraestructura).']);
            }
            $p->forceFill(['estado' => Estado::Cancelado, 'motivo_cancelacion' => $this->texto($motivo, 'motivo_cancelacion', 10, 1000),
                'cerrado_por_id' => $actor->id, 'cerrado_at' => now(), 'saldo_devuelto' => self::saldoNoEjecutado($p)])->save();

            return $p;
        });
    }

    /**
     * Saldo que vuelve al presupuesto al cerrar o cancelar: presupuesto menos lo consumido (costo real sin los materiales
     * del inventario, que ya se descontaron al comprarlos), nunca negativo
     * (un sobrecosto no devuelve nada). Sin presupuesto asignado no hay saldo. Decimal con dos cifras.
     */
    private static function saldoNoEjecutado(ProyectoInfraestructura $p): ?string
    {
        if ($p->presupuesto_monto === null) {
            return null;
        }
        $saldo = max(0, PresupuestoAnual::centavos($p->presupuesto_monto) - app(CostosOperacion::class)->consumoPresupuestarioDeProyecto((int) $p->id));

        return number_format($saldo / 100, 2, '.', '');
    }

    /** @param list<Estado> $desde */
    private function transicion(User $actor, ProyectoInfraestructura $proyecto, array $desde, Estado $hacia, ?callable $condicion = null): ProyectoInfraestructura
    {
        return DB::transaction(function () use ($actor, $proyecto, $desde, $hacia, $condicion) {
            $p = $this->bloquear($proyecto, $desde);
            $this->exigirSupervisor($actor, $p);
            if ($condicion) {
                $condicion($p);
            }
            $p->forceFill(['estado' => $hacia])->save();

            return $p;
        });
    }

    /** @param list<Estado> $estados */
    private function bloquear(ProyectoInfraestructura $proyecto, array $estados): ProyectoInfraestructura
    {
        $p = ProyectoInfraestructura::query()->lockForUpdate()->findOrFail($proyecto->id);
        if (! in_array($p->estado, $estados, true)) {
            throw ValidationException::withMessages(['estado' => 'Acción no disponible con el proyecto «'.$p->estado->etiqueta().'».']);
        }

        return $p;
    }

    private function exigirSupervisor(User $actor, ProyectoInfraestructura $p): void
    {
        if (! $actor->puedeAcceder() || (int) $p->supervisor_id !== $actor->id) {
            throw ValidationException::withMessages(['estado' => 'Solo el Supervisor del proyecto lo planifica y dirige.']);
        }
    }

    /** @return array{contratista_id: ?int, contrato: ?string} */
    private function contrato(array $datos): array
    {
        $contratista = isset($datos['contratista_id']) && $datos['contratista_id'] !== '' ? Proveedor::query()->contratistas()->find((int) $datos['contratista_id']) : null;
        if (isset($datos['contratista_id']) && $datos['contratista_id'] !== '' && $contratista === null) {
            throw ValidationException::withMessages(['contratista_id' => 'Contratista no válido.']);
        }
        $contrato = is_string($datos['contrato'] ?? null) && trim($datos['contrato']) !== '' ? mb_substr(trim($datos['contrato']), 0, 150) : null;

        return ['contratista_id' => $contratista?->id, 'contrato' => $contrato];
    }

    private function texto(mixed $valor, string $campo, int $min, int $max): string
    {
        $texto = is_string($valor) ? trim($valor) : '';
        if (mb_strlen($texto) < $min || mb_strlen($texto) > $max) {
            throw ValidationException::withMessages([$campo => "Indica entre {$min} y {$max} caracteres."]);
        }

        return $texto;
    }
}
