<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PausaTurno extends Model
{
    public $timestamps = false;

    protected $table = 'pausas_turnos';

    protected $fillable = ['turno_id', 'nombre', 'hora_inicio', 'duracion_minuto', 'es_pagada', 'requiere_checada'];

    protected function casts(): array
    {
        return ['duracion_minuto' => 'integer', 'es_pagada' => 'boolean', 'requiere_checada' => 'boolean'];
    }
}
