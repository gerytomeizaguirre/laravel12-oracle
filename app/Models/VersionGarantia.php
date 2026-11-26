<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class VersionGarantia extends Model
{
    public $timestamps = false;

    protected $table = 'versiones_garantia';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las versiones son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las versiones no se eliminan.'));
    }

    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    protected function casts(): array
    {
        return ['datos' => 'array', 'created_at' => 'datetime'];
    }
}
