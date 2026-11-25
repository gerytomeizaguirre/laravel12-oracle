<?php

namespace App\Enums;

/**
 * Estado de autorización de una orden, separado del estado operativo (ARQUITECTURA §5). Se deriva de su
 * última solicitud técnica y de la huella del alcance vigente; no se almacena para no duplicar la verdad.
 */
enum EstadoAutorizacion: string
{
    /** Orden iniciada antes de M5.3, sin solicitudes: conserva su comportamiento anterior. */
    case SinControl = 'sin_control';
    case SinSolicitar = 'sin_solicitar';
    case Pendiente = 'pendiente';
    case Aprobada = 'aprobada';
    /** Aprobada o pendiente sobre una versión del alcance que ya cambió: exige una nueva solicitud. */
    case Desactualizada = 'desactualizada';
    case Devuelta = 'devuelta';
    case Rechazada = 'rechazada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::SinControl => 'Sin control de autorización',
            self::SinSolicitar => 'Autorización no solicitada',
            self::Pendiente => 'Autorización pendiente',
            self::Aprobada => 'Autorización aprobada',
            self::Desactualizada => 'Autorización desactualizada',
            self::Devuelta => 'Devuelta para corregir',
            self::Rechazada => 'Autorización rechazada',
        };
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::SinControl => 'La orden se inició antes del control de autorizaciones (M5.3) y conserva su comportamiento anterior.',
            self::SinSolicitar => 'La ejecución requiere una autorización técnica aprobada. Planifica la orden y envíala a revisión.',
            self::Pendiente => 'Un aprobador designado debe aprobar, devolver o rechazar la solicitud. La ejecución sigue bloqueada.',
            self::Aprobada => 'La versión vigente del alcance está autorizada.',
            self::Desactualizada => 'El alcance cambió después de la solicitud: la autorización anterior no sirve para continuar. Envía una nueva solicitud.',
            self::Devuelta => 'El aprobador pidió correcciones. Ajusta la planificación y reenvía la solicitud.',
            self::Rechazada => 'La solicitud fue rechazada. Para volver a solicitarla, modifica el alcance o cancela la orden.',
        };
    }

    /** Clases del distintivo (paleta existente de SIGO). */
    public function clases(): string
    {
        return match ($this) {
            self::Aprobada => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Pendiente => 'bg-blue-50 text-blue-800 ring-blue-200',
            self::Desactualizada, self::Devuelta => 'bg-amber-50 text-amber-900 ring-amber-200',
            self::Rechazada => 'bg-red-50 text-red-800 ring-red-200',
            self::SinControl, self::SinSolicitar => 'bg-slate-100 text-slate-700 ring-slate-200',
        };
    }
}
