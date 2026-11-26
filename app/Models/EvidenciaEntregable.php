<?php

namespace App\Models;

use App\Support\ArchivosPrivados;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EvidenciaEntregable extends Model
{
    public const DISCO = ArchivosPrivados::DISCO;

    protected $hidden = ['ruta'];

    public $timestamps = false;

    protected $table = 'evidencias_entregable';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las evidencias son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las evidencias no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['tamano' => 'integer', 'created_at' => 'datetime'];
    }

    public function presentacion(): BelongsTo
    {
        return $this->belongsTo(PresentacionEntregable::class, 'presentacion_id');
    }
}
