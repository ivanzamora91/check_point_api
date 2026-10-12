<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasoRotacion extends Model
{
    public $timestamps = false;

    protected $table = 'pasos_rotaciones';

    protected $fillable = ['rotacion_id', 'posicion', 'turno_id'];

    protected function casts(): array
    {
        return ['posicion' => 'integer'];
    }

    /** Nulo = día o semana de descanso. */
    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class)->withTrashed();
    }
}
