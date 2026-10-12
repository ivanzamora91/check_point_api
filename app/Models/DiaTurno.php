<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiaTurno extends Model
{
    public $timestamps = false;

    protected $table = 'dias_turnos';

    protected $fillable = ['turno_id', 'dia_semana', 'es_laboral', 'hora_entrada', 'hora_salida'];

    protected function casts(): array
    {
        return ['dia_semana' => 'integer', 'es_laboral' => 'boolean'];
    }

    /** La salida es al día siguiente cuando es menor o igual a la entrada (p. ej. 22:00 → 06:00). */
    public function cruzaMedianoche(): bool
    {
        return $this->es_laboral && $this->hora_salida <= $this->hora_entrada;
    }
}
