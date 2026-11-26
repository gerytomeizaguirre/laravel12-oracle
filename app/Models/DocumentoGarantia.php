<?php

namespace App\Models;

use App\Support\ArchivosPrivados;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DocumentoGarantia extends Model
{
    public const DISCO = ArchivosPrivados::DISCO;

    protected $hidden = ['ruta'];

    public $timestamps = false;

    protected $table = 'documentos_garantia';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los documentos son inmutables.'));
        static::deleting(fn () => throw new LogicException('Los documentos no se eliminan.'));
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }

    protected function casts(): array
    {
        return ['tamano' => 'integer', 'version_garantia' => 'integer', 'created_at' => 'datetime'];
    }

    public function garantia(): BelongsTo
    {
        return $this->belongsTo(GarantiaContrato::class, 'garantia_id');
    }
}
