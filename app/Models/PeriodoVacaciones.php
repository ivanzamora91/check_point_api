<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Días de vacaciones de un aniversario del empleado (como PERIODOS_VAC de Microsip). */
class PeriodoVacaciones extends ModeloBase
{
    use Auditable;

    public const KRON = 'kron';

    public const CARGA = 'carga';

    protected $table = 'periodos_vacaciones';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'aniversario', 'fecha_inicial', 'dia_otorgado', 'dia_tomado_previo',
        'fecha_caducidad', 'origen', 'clave_externa',
    ];

    protected function casts(): array
    {
        return [
            'aniversario' => 'integer',
            'fecha_inicial' => 'immutable_date',
            'fecha_caducidad' => 'immutable_date',
            'dia_otorgado' => 'float',
            'dia_tomado_previo' => 'float',
        ];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function usos(): HasMany
    {
        return $this->hasMany(UsoPeriodoVacaciones::class, 'periodo_vacaciones_id');
    }

    public function ajustes(): HasMany
    {
        return $this->hasMany(AjusteVacaciones::class, 'periodo_vacaciones_id');
    }
}
