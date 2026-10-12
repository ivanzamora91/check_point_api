<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una corrida del motor de cálculo. */
class EjecucionCalculo extends ModeloBase
{
    public const EN_PROCESO = 'en_proceso';

    public const COMPLETADA = 'completada';

    public const FALLIDA = 'fallida';

    protected $table = 'ejecuciones_calculo';

    protected $fillable = [
        'empresa_id', 'fecha_desde', 'fecha_hasta', 'alcance', 'motivo', 'estatus', 'ejecutado_por',
        'fecha_hora_inicio', 'fecha_hora_fin', 'jornada_calculada', 'jornada_modificada', 'mensaje_error',
    ];

    protected function casts(): array
    {
        return [
            'fecha_desde' => 'date',
            'fecha_hasta' => 'date',
            'alcance' => 'array',
            'fecha_hora_inicio' => 'immutable_datetime',
            'fecha_hora_fin' => 'immutable_datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ejecutor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'ejecutado_por');
    }
}
