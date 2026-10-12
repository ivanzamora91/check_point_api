<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Turno extends ModeloBase
{
    use Auditable, EliminacionLogica, HasFactory;

    protected $table = 'turnos';

    protected $fillable = [
        'empresa_id', 'clave', 'nombre', 'tolerancia_entrada_minuto', 'tolerancia_salida_minuto', 'minimo_extra_minuto', 'activo',
    ];

    protected $attributes = [
        'activo' => true,
        'tolerancia_entrada_minuto' => 10,
        'tolerancia_salida_minuto' => 0,
        'minimo_extra_minuto' => 30,
    ];

    protected function casts(): array
    {
        return [
            'tolerancia_entrada_minuto' => 'integer',
            'tolerancia_salida_minuto' => 'integer',
            'minimo_extra_minuto' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function dias(): HasMany
    {
        return $this->hasMany(DiaTurno::class)->orderBy('dia_semana');
    }

    public function pausas(): HasMany
    {
        return $this->hasMany(PausaTurno::class);
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionTurno::class);
    }

    public function asignacionesVigentes(): HasMany
    {
        return $this->asignaciones()->whereNull('fecha_fin');
    }

    /** Horario del día de la semana ISO (1 = lunes … 7 = domingo). */
    public function dia(int $diaSemana): ?DiaTurno
    {
        return $this->dias->firstWhere('dia_semana', $diaSemana);
    }
}
