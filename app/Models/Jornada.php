<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resultado del cálculo de un día de un empleado. Sólo una versión por día es vigente;
 * las anteriores quedan como historial de recálculos.
 */
class Jornada extends ModeloBase
{
    public const COMPLETA = 'completa';

    public const INCOMPLETA = 'incompleta';

    public const EN_CURSO = 'en_curso';

    public const EN_REVISION = 'en_revision';

    public const AUSENCIA = 'ausencia';

    public const DESCANSO = 'descanso';

    public const FESTIVO = 'festivo';

    public const PERMISO = 'permiso';

    public const SIN_TURNO = 'sin_turno';

    public const ESTATUS = [
        self::COMPLETA, self::INCOMPLETA, self::EN_CURSO, self::EN_REVISION, self::AUSENCIA,
        self::DESCANSO, self::FESTIVO, self::PERMISO, self::SIN_TURNO,
    ];

    protected $table = 'jornadas';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'fecha', 'es_vigente', 'ejecucion_calculo_id', 'tipo_dia', 'turno_id', 'permiso_laboral_id',
        'entrada_programada', 'salida_programada', 'entrada_real', 'salida_real',
        'minuto_programado', 'minuto_trabajado', 'minuto_pausa', 'minuto_neto', 'minuto_retardo',
        'minuto_salida_anticipada', 'minuto_extra_calculado', 'minuto_extra_autorizado',
        'estatus', 'tiene_pendiente', 'detalle', 'huella',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'es_vigente' => 'boolean',
            'tiene_pendiente' => 'boolean',
            'entrada_programada' => 'immutable_datetime',
            'salida_programada' => 'immutable_datetime',
            'entrada_real' => 'immutable_datetime',
            'salida_real' => 'immutable_datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class)->withTrashed();
    }

    public function permiso(): BelongsTo
    {
        return $this->belongsTo(PermisoLaboral::class, 'permiso_laboral_id');
    }

    public function ejecucion(): BelongsTo
    {
        return $this->belongsTo(EjecucionCalculo::class, 'ejecucion_calculo_id');
    }

    public function intervalos(): HasMany
    {
        return $this->hasMany(IntervaloJornada::class)->orderBy('inicio');
    }

    public function incidencias(): HasMany
    {
        return $this->hasMany(Incidencia::class);
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('es_vigente', true);
    }
}
