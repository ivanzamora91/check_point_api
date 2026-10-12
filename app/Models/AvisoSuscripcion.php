<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AvisoSuscripcion extends Model
{
    public $timestamps = false;

    protected $table = 'avisos_suscripciones';

    protected $fillable = [
        'suscripcion_id',
        'tipo',
        'fecha_envio',
    ];

    protected function casts(): array
    {
        return [
            'fecha_envio' => 'datetime',
        ];
    }

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class);
    }
}
