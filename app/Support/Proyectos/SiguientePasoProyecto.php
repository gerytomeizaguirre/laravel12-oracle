<?php

namespace App\Support\Proyectos;

use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Models\Contrato;
use App\Models\Proyecto;
use App\Models\User;

/**
 * Fase 1 (E): «¿Qué sigue?» en la ficha del proyecto. Solo describe; no ejecuta ni salta controles. Cada acción usa
 * las mismas Policies que sus rutas y, cuando no está disponible, explica el motivo (estado, rol o requisito).
 * No crea estados ni fuerza «Finalizada»: los actos reales siguen en la orden central (M5) y en M10.
 */
class SiguientePasoProyecto
{
    /**
     * @return list<array{accion: string, disponible: bool, motivo: ?string, url: ?string}>
     */
    public static function para(User $actor, Proyecto $proyecto, bool $preparacionLista): array
    {
        $orden = $proyecto->operacion;
        $estado = $orden->estado;
        $motivoRol = self::motivoRol($actor);
        $pasos = [];

        if ($estado->terminal()) {
            return [['accion' => 'El proyecto está '.mb_strtolower($estado->etiqueta()).'.', 'disponible' => false,
                'motivo' => 'Un proyecto finalizado o cancelado no admite más cambios; su historial se conserva para consulta.', 'url' => null]];
        }

        $puedeEditar = $actor->can('update', $proyecto);
        $pasos[] = ['accion' => 'Editar la ficha y planificar hitos y entregables', 'disponible' => $puedeEditar,
            'motivo' => $puedeEditar ? null : ($estado !== EstadoOperacion::Borrador
                ? 'La orden central ya no está en borrador: el alcance queda protegido hasta que exista un flujo de reautorización.'
                : $motivoRol),
            'url' => $puedeEditar ? route('proyectos.edit', $proyecto) : null];

        $gestiona = $actor->can('cambiarEstado', $orden);
        $verOrden = $actor->can('view', $orden) ? route('operaciones.show', $orden) : null;
        [$accion, $requisito] = match ($estado) {
            EstadoOperacion::Borrador => ['Planificar la orden central (pasa a «Planificada»)', $proyecto->justificacionMixtaCompleta() ? null
                : 'No puedes planificar este proyecto porque todavía falta la justificación de la ejecución mixta (ver arriba).'],
            EstadoOperacion::Planificada => ['Solicitar la autorización técnica e iniciar la ejecución',
                $preparacionLista ? null : 'Faltan requisitos de la modalidad (ver «Preparación de la modalidad»). Sin ellos la orden no puede iniciar.'],
            EstadoOperacion::EnEjecucion => ['Registrar el avance y solicitar la recepción técnica (pasa a «En revisión»)', null],
            EstadoOperacion::EnRevision => ['Decidir la recepción técnica',
                'Finalizar exige la recepción conforme por un aprobador distinto y, después, el cierre financiero de M10. No se puede forzar.'],
            default => ['Sin acciones', null],
        };
        $pasos[] = ['accion' => $accion, 'disponible' => $gestiona && $requisito === null,
            'motivo' => ! $gestiona ? $motivoRol : $requisito,
            'url' => $gestiona ? $verOrden : null];

        if ($proyecto->modalidad->value !== 'interna') {
            $puedeContratar = $actor->can('create', [Contrato::class, $proyecto]);
            $pasos[] = ['accion' => 'Registrar un contrato (queda en borrador hasta formalizarlo)', 'disponible' => $puedeContratar,
                'motivo' => $puedeContratar ? null : ($actor->rolDefinido() === Rol::Administrador ? $motivoRol
                    : 'Registrar contratos requiere la facultad contractual de gestor en el área y el proceso del proyecto (la designa el Administrador).'),
                'url' => $puedeContratar ? route('contratos.create', $proyecto) : null];
        }

        return $pasos;
    }

    private static function motivoRol(User $actor): string
    {
        return match ($actor->rolDefinido()) {
            Rol::Administrador => 'El Administrador consulta el proyecto, pero no realiza actos operativos: los gestiona el Supervisor del área.',
            Rol::Supervisor => 'Solo el Supervisor del área responsable, con el proceso del proyecto asignado, puede gestionarlo.',
            default => 'Tu rol permite consultar el proyecto; su gestión corresponde al Supervisor del área.',
        };
    }
}
