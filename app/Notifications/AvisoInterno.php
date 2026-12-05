<?php

namespace App\Notifications;

use App\Notifications\Canales\CanalAvisoInterno;
use Illuminate\Notifications\Notification;

/**
 * M11.2: aviso interno de un evento de negocio. Solo texto plano mínimo (sin importes, datos bancarios, tokens, rutas
 * privadas, nombres de archivo ni comentarios) y una referencia a la entidad; el enlace se construye al mostrarlo con
 * rutas internas y se reautoriza al abrirlo. Síncrono, sin colas ni canales externos.
 */
class AvisoInterno extends Notification
{
    /** Tipos de aviso y su etiqueta. */
    public const TIPOS = [
        'actividad.asignada' => 'Asignación de actividad',
        'ticket.asignado' => 'Asignación de ticket',
        'autorizacion.solicitada' => 'Solicitud de autorización',
        'autorizacion.decidida' => 'Decisión de autorización',
        // D6: decisión económica pendiente sin persona independiente elegible (aviso al Administrador, sin importes).
        'economico.sin_decisor' => 'Decisión económica sin decisor independiente',
        'recepcion.solicitada' => 'Solicitud de recepción técnica',
        'reserva.registrada' => 'Reserva para tu actividad',
        'reserva.cancelada' => 'Reserva cancelada',
        // Fase 4 (D-03/D-08): avisos internos a los Supervisores del proceso; nunca externos.
        'lectura.revision' => 'Lectura pendiente de revisión',
        'lectura.devuelta' => 'Lectura devuelta para corrección',
        'condicion.alerta' => 'Alerta de condición',
        // Tareas de mantenimientos y proyectos: pendientes de hoy y atrasadas (al iniciar sesión o abrir el trabajo de hoy).
        'tarea.hoy' => 'Tarea para hoy',
        'tarea.atrasada' => 'Tarea atrasada',
        // Supervisión del presupuesto anual (administradores y auditores).
        'presupuesto.movimiento' => 'Movimiento de presupuesto',
        // Inventario de consumo: la existencia de un material llegó a su punto de reorden (custodios del área).
        'material.reorden' => 'Material en punto de reorden',
        // Adquisiciones: solicitud por aprobar (Supervisores del área) y decisión (solicitante).
        'compra.solicitada' => 'Solicitud de compra por aprobar',
        'compra.decidida' => 'Decisión sobre tu solicitud de compra',
        // Adquisiciones, etapa 2: factura registrada, por pagar (otros Supervisores del área).
        'compra.factura' => 'Factura de compra por pagar',
        // Inventario, etapa 2: traslado por recibir (área de destino) y conteo físico por aprobar.
        'traslado.enviado' => 'Traslado de material por recibir',
        'conteo.presentado' => 'Conteo físico por aprobar',
        // Plazos de atención (SLA, D-34 provisional): ticket con la respuesta o la resolución por vencer o vencida.
        'sla.riesgo' => 'Plazo de ticket por vencer',
        'sla.vencido' => 'Plazo de ticket vencido',
        'sla.mantenimiento_riesgo' => 'Plazo de mantenimiento por vencer',
        'sla.mantenimiento_vencido' => 'Plazo de mantenimiento vencido',
    ];

    public function __construct(
        public readonly string $tipo,
        public readonly string $clave,
        public readonly string $titulo,
        public readonly string $mensaje,
        public readonly string $entidadTipo,
        public readonly int $entidadId,
    ) {}

    /** @return list<class-string> */
    public function via(object $notifiable): array
    {
        return [CanalAvisoInterno::class];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->tipo;
    }

    /** @return array{tipo: string, titulo: string, mensaje: string, entidad_tipo: string, entidad_id: int} */
    public function toDatabase(object $notifiable): array
    {
        return [
            'tipo' => $this->tipo,
            'titulo' => mb_substr($this->titulo, 0, 200),
            'mensaje' => mb_substr($this->mensaje, 0, 300),
            'entidad_tipo' => $this->entidadTipo,
            'entidad_id' => $this->entidadId,
        ];
    }
}
