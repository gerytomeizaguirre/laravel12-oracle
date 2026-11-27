<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Queries\Presupuestos\AutorizacionPresupuestaria;

/**
 * M5.3: alcance autorizable, huella de versión y estado de autorización de una orden.
 *
 * Alcance autorizable (propuesta pendiente de ratificar en D-04): datos de la orden que definen el trabajo
 * (nombre, objetivo, descripción, contexto, área, supervisor y período) y sus actividades vigentes (nombre,
 * descripción, responsable, período y versión del catálogo). Cualquier cambio en ellos produce otra huella y
 * deja desactualizada la autorización anterior. Prioridad, estados, avance, tareas y reservas no forman parte
 * de la huella: las reservas se copian como recursos previstos solo a título informativo.
 *
 * Política de requerimiento: toda orden necesita autorización técnica para iniciar su ejecución. No existe
 * todavía una política institucional que declare órdenes «sin autorización requerida» (D-04); hasta que se
 * defina, ninguna orden queda exenta. Las órdenes iniciadas antes de M5.3 sin solicitudes conservan su
 * comportamiento anterior (EstadoAutorizacion::SinControl).
 */
class AutorizacionOrden
{
    /** Estados operativos en que puede solicitarse autorización (planificada o para reautorizar trabajo iniciado). */
    public const ESTADOS_SOLICITABLES = [EstadoOperacion::Planificada, EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision];

    public function __construct(private AutorizacionPresupuestaria $presupuestaria) {}

    /** @return array{orden: array<string, mixed>, actividades: list<array<string, mixed>>, recursos: list<array<string, mixed>>} */
    public function alcance(Operacion $operacion): array
    {
        $fecha = fn ($valor) => $valor?->format('Y-m-d');
        $entero = fn ($valor) => $valor === null ? null : (int) $valor;
        // Fila propia: la instancia recibida puede venir cargada con un subconjunto de columnas (p. ej. la relación
        // `operacion` de una actividad) y los campos ausentes alterarían la huella.
        $orden = Operacion::query()->whereKey($operacion->getKey())->firstOrFail(['id', 'nombre', 'objetivo', 'descripcion',
            'area_id', 'supervisor_id', 'proceso_id', 'subarea_id', 'activo_id', 'fecha_inicio', 'fecha_limite']);

        return [
            'orden' => [
                'nombre' => (string) $orden->nombre,
                'objetivo' => (string) $orden->objetivo,
                'descripcion' => $orden->descripcion === null ? null : (string) $orden->descripcion,
                'area_id' => $entero($orden->area_id),
                'supervisor_id' => $entero($orden->supervisor_id),
                'proceso_id' => $entero($orden->proceso_id),
                'subarea_id' => $entero($orden->subarea_id),
                'activo_id' => $entero($orden->activo_id),
                'fecha_inicio' => $fecha($orden->fecha_inicio),
                'fecha_limite' => $fecha($orden->fecha_limite),
            ],
            'actividades' => $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->orderBy('id')
                ->get(['id', 'codigo', 'nombre', 'descripcion', 'responsable_id', 'fecha_inicio', 'fecha_limite', 'version_catalogo_actividad_id'])
                ->map(fn ($a) => [
                    'id' => (int) $a->id, 'codigo' => $a->codigo, 'nombre' => (string) $a->nombre, 'descripcion' => (string) $a->descripcion,
                    'responsable_id' => (int) $a->responsable_id, 'fecha_inicio' => $fecha($a->fecha_inicio), 'fecha_limite' => $fecha($a->fecha_limite),
                    'version_catalogo_actividad_id' => $entero($a->version_catalogo_actividad_id),
                ])->all(),
            'recursos' => $operacion->reservas()->where('estado', '!=', EstadoReserva::Cancelada->value)->orderBy('id')
                ->get(['id', 'codigo', 'recurso_id', 'actividad_id', 'cantidad', 'inicio', 'fin'])
                ->map(fn ($r) => [
                    'reserva_id' => (int) $r->id, 'codigo' => $r->codigo, 'recurso_id' => (int) $r->recurso_id, 'actividad_id' => $entero($r->actividad_id),
                    'cantidad' => (int) $r->cantidad, 'inicio' => $r->inicio?->toIso8601String(), 'fin' => $r->fin?->toIso8601String(),
                ])->all(),
        ];
    }

    /** Huella SHA-256 de la parte autorizable (orden y actividades); los recursos previstos son informativos. */
    public function huella(array $alcance): string
    {
        $codigos = array_map(fn (array $a) => array_diff_key($a, ['codigo' => true]), $alcance['actividades']);

        return hash('sha256', json_encode([$alcance['orden'], $codigos], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function huellaActual(Operacion $operacion): string
    {
        return $this->huella($this->alcance($operacion));
    }

    public function ultima(Operacion $operacion, TipoAutorizacion $tipo = TipoAutorizacion::Tecnica): ?SolicitudAutorizacion
    {
        return $operacion->solicitudesAutorizacion()->where('tipo', $tipo->value)->orderByDesc('numero')->first();
    }

    public function estado(Operacion $operacion, ?SolicitudAutorizacion $ultima = null, ?string $huella = null): EstadoAutorizacion
    {
        $ultima ??= $this->ultima($operacion);
        if ($ultima === null) {
            return in_array($operacion->estado, [EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision, EstadoOperacion::Finalizada], true)
                ? EstadoAutorizacion::SinControl : EstadoAutorizacion::SinSolicitar;
        }
        $vigente = fn () => $ultima->huella === ($huella ?? $this->huellaActual($operacion));

        return match ($ultima->estado) {
            EstadoSolicitudAutorizacion::Pendiente => $vigente() ? EstadoAutorizacion::Pendiente : EstadoAutorizacion::Desactualizada,
            EstadoSolicitudAutorizacion::Aprobada => $vigente() ? EstadoAutorizacion::Aprobada : EstadoAutorizacion::Desactualizada,
            EstadoSolicitudAutorizacion::Devuelta => EstadoAutorizacion::Devuelta,
            EstadoSolicitudAutorizacion::Rechazada => EstadoAutorizacion::Rechazada,
            // Una sustituida nunca es la última: la reemplaza la solicitud siguiente.
            EstadoSolicitudAutorizacion::Sustituida => EstadoAutorizacion::Desactualizada,
        };
    }

    /**
     * Planificada → en ejecución: exige autorización técnica aprobada sobre el alcance vigente y, si la orden tiene
     * presupuesto (M10.1, RF-085), una versión aprobada.
     */
    public function impedimentoParaIniciar(Operacion $operacion): ?string
    {
        $estado = $this->estado($operacion);
        if ($estado !== EstadoAutorizacion::Aprobada) {
            return $this->mensaje($estado, 'iniciar la ejecución');
        }

        return $this->presupuestaria->impedimentoParaIniciar($operacion);
    }

    /**
     * Continuar el trabajo (registrar avance, completar tareas, entregar recursos, reanudar, enviar a revisión
     * o finalizar): bloqueado si la orden está bajo el control de autorización y no tiene una aprobación
     * vigente. Las órdenes iniciadas antes de M5.3 sin solicitudes no se bloquean.
     */
    /** Con $accion null devuelve solo el motivo (para quien ya antepone «No se puede …»). */
    public function impedimentoParaContinuar(Operacion $operacion, ?string $accion = 'continuar el trabajo'): ?string
    {
        $estado = $this->estado($operacion);

        return in_array($estado, [EstadoAutorizacion::Aprobada, EstadoAutorizacion::SinControl], true) ? null : $this->mensaje($estado, $accion);
    }

    private function mensaje(EstadoAutorizacion $estado, ?string $accion): string
    {
        $motivo = match ($estado) {
            EstadoAutorizacion::Pendiente => 'la autorización técnica está pendiente de decisión.',
            EstadoAutorizacion::Desactualizada => 'el alcance cambió después de la autorización. Envía una nueva solicitud y espera su aprobación.',
            EstadoAutorizacion::Devuelta => 'la autorización fue devuelta para corregir. Ajusta la planificación y reenvíala.',
            EstadoAutorizacion::Rechazada => 'la autorización técnica fue rechazada.',
            default => 'falta la autorización técnica aprobada. Envía la orden a revisión.',
        };

        return $accion === null ? $motivo : "No se puede {$accion}: {$motivo}";
    }
}
