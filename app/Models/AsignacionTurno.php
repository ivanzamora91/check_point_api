<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Turno fijo o rotación de un empleado durante un periodo. */
class AsignacionTurno extends ModeloBase
{
    use Auditable;

    protected $table = 'asignaciones_turnos';

    protected $fillable = [
        'empleado_id', 'turno_id', 'rotacion_id', 'posicion_inicial', 'fecha_inicio', 'fecha_fin', 'motivo', 'registrado_por',
    ];

    protected function casts(): array
    {
        return ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'posicion_inicial' => 'integer'];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class)->withTrashed();
    }

    public function rotacion(): BelongsTo
    {
        return $this->belongsTo(Rotacion::class)->withTrashed();
    }
}
