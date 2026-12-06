<?php

namespace App\Actions\Organizacion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoPrestamo;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\PrestamoOperador;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Préstamo temporal de operadores (docs/SIGO_VERSION_REDUCIDA.md §5): lo solicita el Supervisor de destino para un
 * mantenimiento o proyecto y un período; lo autoriza el Supervisor de origen. Es exclusivo (un operador no tiene dos
 * préstamos abiertos que se solapen) y no se autoriza mientras el operador tenga tareas sin completar fuera del
 * destino. Vence solo al pasar su fin; la prórroga la pide el destino y la autoriza el origen.
 */
class GestionPrestamos
{
    public function __construct(private RegistrarAuditoria $auditoria, private AlcanceInfraestructura $alcance) {}

    /** @param  array{operador_id: int, destino_id: int, inicio: string, fin: string, motivo: string, mantenimiento_id?: ?int, proyecto_infraestructura_id?: ?int}  $datos */
    public function solicitar(User $actor, array $datos): PrestamoOperador
    {
        return DB::transaction(function () use ($actor, $datos) {
            $destino = InfraestructuraCritica::query()->findOrFail($datos['destino_id']);
            if (! $this->alcance->gestiona($actor, $destino)) {
                throw new AuthorizationException('Solo el Supervisor de la infraestructura de destino solicita operadores.');
            }
            $operador = User::query()->lockForUpdate()->find($datos['operador_id']);
            if ($operador === null || ! $operador->activo || $operador->rol !== Rol::Operador->value || $operador->infraestructura_base_id === null) {
                throw ValidationException::withMessages(['operador_id' => 'Selecciona un operador activo con infraestructura base.']);
            }
            if ((int) $operador->infraestructura_base_id === $destino->id) {
                throw ValidationException::withMessages(['operador_id' => 'El operador ya pertenece a esta infraestructura.']);
            }
            [$mantenimientoId, $proyectoId] = $this->trabajo($destino, $datos);
            [$inicio, $fin] = $this->periodo($datos['inicio'], $datos['fin']);
            $this->exigirExclusivo($operador, $inicio, $fin);
            if (mb_strlen(trim($datos['motivo'])) < 5) {
                throw ValidationException::withMessages(['motivo' => 'Indica para qué se necesita el apoyo.']);
            }

            $prestamo = new PrestamoOperador;
            $prestamo->forceFill(['operador_id' => $operador->id, 'origen_id' => $operador->infraestructura_base_id, 'destino_id' => $destino->id,
                'mantenimiento_id' => $mantenimientoId, 'proyecto_infraestructura_id' => $proyectoId, 'inicio' => $inicio, 'fin' => $fin, 'motivo' => trim($datos['motivo']),
                'estado' => EstadoPrestamo::Solicitado, 'solicitado_por_id' => $actor->id])->save();
            $this->registrar('prestamo.solicitado', $prestamo, $actor, ['estado', 'inicio', 'fin', 'motivo']);

            return $prestamo;
        });
    }

    public function decidir(User $actor, PrestamoOperador $prestamo, bool $autorizar, ?string $motivo = null): void
    {
        DB::transaction(function () use ($actor, $prestamo, $autorizar, $motivo) {
            $prestamo = PrestamoOperador::query()->lockForUpdate()->findOrFail($prestamo->id);
            if (! $this->alcance->gestiona($actor, (int) $prestamo->origen_id)) {
                throw new AuthorizationException('Solo el Supervisor de la infraestructura de origen decide el préstamo.');
            }
            if ($prestamo->estado !== EstadoPrestamo::Solicitado || $prestamo->fin->toDateString() < AlcanceInfraestructura::hoy()) {
                throw ValidationException::withMessages(['decision' => 'El préstamo ya no está pendiente de decisión.']);
            }
            if ($autorizar) {
                $operador = User::query()->lockForUpdate()->findOrFail($prestamo->operador_id);
                $this->exigirSinTareasPendientes($operador, (int) $prestamo->destino_id);
                $this->exigirExclusivo($operador, $prestamo->inicio->toDateString(), $prestamo->fin->toDateString(), $prestamo->id);
            } elseif (mb_strlen(trim((string) $motivo)) < 5) {
                throw ValidationException::withMessages(['motivo_decision' => 'Indica el motivo del rechazo.']);
            }
            $prestamo->forceFill(['estado' => $autorizar ? EstadoPrestamo::Autorizado : EstadoPrestamo::Rechazado, 'decidido_por_id' => $actor->id,
                'decidido_at' => now(), 'motivo_decision' => $motivo === null ? null : trim($motivo)])->save();
            $this->registrar($autorizar ? 'prestamo.autorizado' : 'prestamo.rechazado', $prestamo, $actor, ['estado']);
        });
    }

    public function solicitarProrroga(User $actor, PrestamoOperador $prestamo, string $hasta, string $motivo): void
    {
        DB::transaction(function () use ($actor, $prestamo, $hasta, $motivo) {
            $prestamo = PrestamoOperador::query()->lockForUpdate()->findOrFail($prestamo->id);
            if (! $this->alcance->gestiona($actor, (int) $prestamo->destino_id)) {
                throw new AuthorizationException('Solo el Supervisor de destino solicita la prórroga.');
            }
            if ($prestamo->estado !== EstadoPrestamo::Autorizado || $prestamo->fin->toDateString() < AlcanceInfraestructura::hoy()) {
                throw ValidationException::withMessages(['prorroga_hasta' => 'Solo se prorroga un préstamo autorizado que no ha vencido.']);
            }
            if ($prestamo->prorroga_hasta !== null) {
                throw ValidationException::withMessages(['prorroga_hasta' => 'Ya hay una prórroga pendiente de decisión.']);
            }
            [, $nuevoFin] = $this->periodo($prestamo->inicio->toDateString(), $hasta, false);
            if ($nuevoFin <= $prestamo->fin->toDateString()) {
                throw ValidationException::withMessages(['prorroga_hasta' => 'La prórroga debe terminar después del fin actual.']);
            }
            if (mb_strlen(trim($motivo)) < 5) {
                throw ValidationException::withMessages(['motivo_prorroga' => 'Indica el motivo de la prórroga.']);
            }
            $operador = User::query()->findOrFail($prestamo->operador_id);
            $this->exigirExclusivo($operador, $prestamo->inicio->toDateString(), $nuevoFin, $prestamo->id);
            $prestamo->forceFill(['prorroga_hasta' => $nuevoFin, 'prorroga_solicitada_por_id' => $actor->id, 'motivo_prorroga' => trim($motivo)])->save();
            $this->registrar('prestamo.prorroga_solicitada', $prestamo, $actor, ['prorroga_hasta', 'motivo']);
        });
    }

    public function decidirProrroga(User $actor, PrestamoOperador $prestamo, bool $autorizar): void
    {
        DB::transaction(function () use ($actor, $prestamo, $autorizar) {
            $prestamo = PrestamoOperador::query()->lockForUpdate()->findOrFail($prestamo->id);
            if (! $this->alcance->gestiona($actor, (int) $prestamo->origen_id)) {
                throw new AuthorizationException('Solo el Supervisor de origen decide la prórroga.');
            }
            if ($prestamo->prorroga_hasta === null) {
                throw ValidationException::withMessages(['prorroga_hasta' => 'No hay una prórroga pendiente.']);
            }
            $campos = ['prorroga_hasta' => null, 'prorroga_solicitada_por_id' => null, 'motivo_prorroga' => null];
            if ($autorizar) {
                $campos['fin'] = $prestamo->prorroga_hasta;
            }
            $prestamo->forceFill($campos)->save();
            $this->registrar($autorizar ? 'prestamo.prorroga_autorizada' : 'prestamo.prorroga_rechazada', $prestamo, $actor, ['fin', 'prorroga_hasta']);
        });
    }

    /** @return array{0: ?int, 1: ?int} mantenimiento o proyecto de destino que necesita el apoyo (uno de los dos). */
    private function trabajo(InfraestructuraCritica $destino, array $datos): array
    {
        $mantenimientoId = ($datos['mantenimiento_id'] ?? null) ?: null;
        $proyectoId = ($datos['proyecto_infraestructura_id'] ?? null) ?: null;
        if (($mantenimientoId === null) === ($proyectoId === null)) {
            throw ValidationException::withMessages(['mantenimiento_id' => 'Indica el mantenimiento o el proyecto que necesita el apoyo (uno de los dos).']);
        }
        if ($mantenimientoId !== null) {
            $enDestino = Mantenimiento::query()->whereKey($mantenimientoId)
                ->whereHas('activo', fn ($q) => $q->where('infraestructura_id', $destino->id))->exists();
            if (! $enDestino) {
                throw ValidationException::withMessages(['mantenimiento_id' => 'El mantenimiento debe ser de un activo de la infraestructura de destino.']);
            }
        } else {
            $proyecto = ProyectoInfraestructura::query()->find($proyectoId);
            if ($proyecto === null || $proyecto->estado->terminal() || (int) $proyecto->infraestructura_id !== $destino->id) {
                throw ValidationException::withMessages(['proyecto_infraestructura_id' => 'El proyecto debe estar abierto y ser de la infraestructura de destino.']);
            }
        }

        return [$mantenimientoId === null ? null : (int) $mantenimientoId, $proyectoId === null ? null : (int) $proyectoId];
    }

    /** @return array{0: string, 1: string} fechas civiles AAAA-MM-DD; inicio desde hoy (salvo prórroga) y fin no anterior al inicio. */
    private function periodo(string $inicio, string $fin, bool $inicioDesdeHoy = true): array
    {
        foreach (['inicio' => $inicio, 'fin' => $fin] as $campo => $valor) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1 || CarbonImmutable::createFromFormat('!Y-m-d', $valor)?->toDateString() !== $valor) {
                throw ValidationException::withMessages([$campo => 'Indica una fecha válida (AAAA-MM-DD).']);
            }
        }
        if ($inicioDesdeHoy && $inicio < AlcanceInfraestructura::hoy()) {
            throw ValidationException::withMessages(['inicio' => 'El préstamo no puede comenzar en una fecha pasada.']);
        }
        if ($fin < $inicio) {
            throw ValidationException::withMessages(['fin' => 'El fin no puede ser anterior al inicio.']);
        }

        return [$inicio, $fin];
    }

    private function exigirExclusivo(User $operador, string $inicio, string $fin, ?int $excepto = null): void
    {
        $choca = PrestamoOperador::query()->where('operador_id', $operador->id)
            ->whereIn('estado', [EstadoPrestamo::Solicitado->value, EstadoPrestamo::Autorizado->value])
            ->when($excepto, fn ($q) => $q->whereKeyNot($excepto))
            ->where('inicio', '<=', $fin)->where('fin', '>=', $inicio)->exists();
        if ($choca) {
            throw ValidationException::withMessages(['operador_id' => 'El operador ya tiene un préstamo en ese período: no puede estar prestado a dos infraestructuras a la vez.']);
        }
    }

    /** Las tareas pendientes deben gestionarse antes del traslado: bloquea si tiene tareas sin completar fuera del destino. */
    private function exigirSinTareasPendientes(User $operador, int $destinoId): void
    {
        $pendientes = TareaTrabajo::query()->where('responsable_id', $operador->id)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->where(fn ($q) => $q->whereNull('mantenimiento_id')
                ->orWhereDoesntHave('mantenimiento.activo', fn ($a) => $a->where('infraestructura_id', $destinoId)))
            ->count();
        if ($pendientes > 0) {
            throw ValidationException::withMessages(['decision' => "El operador tiene {$pendientes} ".($pendientes === 1 ? 'tarea' : 'tareas')
                .' sin completar en su infraestructura: reasígnalas o espera a que se completen antes de autorizar el préstamo.']);
        }
    }

    private function registrar(string $accion, PrestamoOperador $p, User $actor, array $campos): void
    {
        $this->auditoria->registrarOrganizacionInfraestructura($accion, 'prestamo_operador', $p->id, $actor, $p->operador()->first(), $campos, [
            'operador_id' => $p->operador_id, 'origen_id' => $p->origen_id, 'destino_id' => $p->destino_id, 'mantenimiento_id' => $p->mantenimiento_id,
            'proyecto_infraestructura_id' => $p->proyecto_infraestructura_id, 'estado' => $p->estado->value, 'inicio' => $p->inicio?->toDateString(), 'fin' => $p->fin?->toDateString(),
            'prorroga_hasta' => $p->prorroga_hasta?->toDateString(),
        ]);
    }
}
