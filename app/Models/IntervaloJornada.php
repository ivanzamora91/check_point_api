<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tramo de trabajo o de comida de una jornada, con las checadas que lo delimitan. */
class IntervaloJornada extends ModeloBase
{
    public const TRABAJO = 'trabajo';

    public const COMIDA = 'comida';

    public $timestamps = false;

    protected $table = 'intervalos_jornadas';

    protected $fillable = ['jornada_id', 'tipo', 'inicio', 'fin', 'minuto', 'evento_inicio_id', 'evento_fin_id'];

    protected function casts(): array
    {
        return ['inicio' => 'immutable_datetime', 'fin' => 'immutable_datetime'];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }
}
