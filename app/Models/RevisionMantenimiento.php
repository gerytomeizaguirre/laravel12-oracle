<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Revisión de calidad de un mantenimiento: lista de verificación, resultado y observaciones. No se edita. */
class RevisionMantenimiento extends Model
{
    protected $table = 'revisiones_mantenimiento';

    protected $fillable = [];

    /** Lista de verificación de calidad. Cerrar exige marcar todos los puntos. */
    public const LISTA = [
        'tareas' => 'Las tareas previstas se ejecutaron completas',
        'evidencias' => 'Las evidencias y los tiempos están registrados',
        'materiales' => 'El consumo de materiales está registrado',
        'equipo' => 'El activo quedó operativo y el área limpia y segura',
    ];

    protected function casts(): array
    {
        return ['conforme' => 'boolean', 'lista' => 'array'];
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisor_id');
    }
}
