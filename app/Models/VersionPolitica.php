<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class VersionPolitica extends ModeloBase
{
    use Auditable;

    /** Campos que se heredan cuando vienen nulos. */
    public const CAMPOS_REGLA = [
        'permite_boton', 'permite_gps', 'permite_facial', 'permite_facial_gps', 'permite_kiosco',
        'requiere_prueba_vida', 'permite_fuera_linea', 'precision_maxima_metro', 'restringe_ubicacion',
        'modalidad_comida', 'duracion_comida_minuto', 'tolerancia_comida_minuto', 'es_comida_pagada',
    ];

    public const MODALIDADES_COMIDA = ['sin_descuento', 'tiempo_fijo', 'por_checada', 'flexible'];

    /** Valores con los que nace la política de toda empresa. */
    public const VALORES_INICIALES = [
        'permite_boton' => true,
        'permite_gps' => true,
        'permite_facial' => false,
        'permite_facial_gps' => false,
        'permite_kiosco' => false,
        'requiere_prueba_vida' => false,
        'permite_fuera_linea' => true,
        'precision_maxima_metro' => 100,
        'restringe_ubicacion' => false,
        'modalidad_comida' => 'sin_descuento',
        'duracion_comida_minuto' => 60,
        'tolerancia_comida_minuto' => 10,
        'es_comida_pagada' => false,
    ];

    protected $table = 'versiones_politicas';

    protected $fillable = [
        'politica_asistencia_id', 'version', 'fecha_inicio_vigencia', 'fecha_fin_vigencia',
        ...self::CAMPOS_REGLA,
        'creado_por', 'motivo',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio_vigencia' => 'date',
            'fecha_fin_vigencia' => 'date',
            'permite_boton' => 'boolean',
            'permite_gps' => 'boolean',
            'permite_facial' => 'boolean',
            'permite_facial_gps' => 'boolean',
            'permite_kiosco' => 'boolean',
            'requiere_prueba_vida' => 'boolean',
            'permite_fuera_linea' => 'boolean',
            'precision_maxima_metro' => 'integer',
            'restringe_ubicacion' => 'boolean',
            'duracion_comida_minuto' => 'integer',
            'tolerancia_comida_minuto' => 'integer',
            'es_comida_pagada' => 'boolean',
        ];
    }

    public function politica(): BelongsTo
    {
        return $this->belongsTo(PoliticaAsistencia::class, 'politica_asistencia_id');
    }

    public function ubicaciones(): BelongsToMany
    {
        return $this->belongsToMany(UbicacionLaboral::class, 'versiones_politicas_ubicaciones', 'version_politica_id', 'ubicacion_laboral_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }
}
