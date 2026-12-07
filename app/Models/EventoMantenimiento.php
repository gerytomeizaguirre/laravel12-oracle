<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historial de ejecución de mantenimientos, proyectos y sus tareas. No se edita ni se elimina. */
class EventoMantenimiento extends Model
{
    protected $table = 'eventos_mantenimiento';

    public $timestamps = false;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial no se elimina.'));
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** Nombre legible de la acción para el historial (antes se mostraba el código interno, p. ej. «materiales.cerrados»). */
    public function etiqueta(): string
    {
        return [
            'mantenimiento.programado' => 'Programado', 'mantenimiento.actualizado' => 'Programación editada',
            'mantenimiento.aprobado' => 'Aprobado', 'mantenimiento.en_ejecucion' => 'Ejecución iniciada',
            'mantenimiento.en_revision' => 'Enviado a revisión', 'mantenimiento.finalizado' => 'Cerrado con revisión conforme',
            'mantenimiento.cancelado' => 'Cancelado', 'mantenimiento.revision_no_conforme' => 'Revisión no conforme: vuelve a ejecución',
            'mantenimiento.responsable_asignado' => 'Encargado asignado', 'mantenimiento.siguiente_programado' => 'Siguiente ocurrencia programada',
            'mantenimiento.eliminado' => 'Eliminado', 'mantenimiento.restaurado' => 'Restaurado',
            'tarea.creada' => 'Tarea creada', 'tarea.actualizada' => 'Tarea editada', 'tarea.eliminada' => 'Tarea eliminada',
            'tarea.restaurada' => 'Tarea restaurada', 'tarea.reasignada' => 'Tarea reasignada', 'tarea.operadores' => 'Operadores de la tarea cambiados',
            'tarea.reabierta' => 'Tarea reabierta', 'tarea.pendiente' => 'Tarea pendiente', 'tarea.en_progreso' => 'Tarea en progreso',
            'tarea.completada' => 'Tarea completada',
            'presupuesto.compromiso' => 'Costo comprometido', 'presupuesto.gasto' => 'Gasto registrado', 'presupuesto.ingreso' => 'Ingreso registrado',
            'materiales.solicitados' => 'Materiales solicitados', 'materiales.autorizada' => 'Materiales autorizados',
            'materiales.autorizada_parcial' => 'Materiales autorizados en parte', 'materiales.rechazada' => 'Solicitud de materiales rechazada',
            'materiales.entregados' => 'Materiales entregados', 'materiales.cerrados' => 'Consumo de materiales registrado',
            'reporte_publico.vinculado' => 'Creado desde un reporte por QR', 'reporte_publico.verificado' => 'Reparación verificada',
        ][$this->accion] ?? ucfirst(str_replace(['_', '.'], [' ', ': '], $this->accion));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function registrar(?User $actor, string $accion, ?string $detalle, array $contexto): self
    {
        $evento = new self;
        $evento->forceFill($contexto + ['user_id' => $actor?->id, 'accion' => $accion,
            'detalle' => $detalle === null ? null : mb_substr($detalle, 0, 500), 'created_at' => now()])->save();

        return $evento;
    }
}
