<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Días de un aniversario que consume una solicitud de vacaciones autorizada. */
class UsoPeriodoVacaciones extends ModeloBase
{
    protected $table = 'usos_periodos_vacaciones';

    protected $fillable = ['permiso_laboral_id', 'periodo_vacaciones_id', 'dia'];

    protected function casts(): array
    {
        return ['dia' => 'float'];
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoVacaciones::class, 'periodo_vacaciones_id');
    }

    public function permiso(): BelongsTo
    {
        return $this->belongsTo(PermisoLaboral::class, 'permiso_laboral_id');
    }
}
