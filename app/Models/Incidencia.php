<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Algo que revisar en la asistencia de un día: falta, retardo, checada faltante… */
class Incidencia extends ModeloBase
{
    use Auditable;

    public const FALTA = 'falta';

    public const RETARDO = 'retardo';

    public const SALIDA_ANTICIPADA = 'salida_anticipada';

    public const CHECADA_FALTANTE = 'checada_faltante';

    public const COMIDA_EXCEDIDA = 'comida_excedida';

    public const COMIDA_NO_REGISTRADA = 'comida_no_registrada';

    public const TRABAJO_EN_DESCANSO = 'trabajo_en_descanso';

    public const TRABAJO_EN_FESTIVO = 'trabajo_en_festivo';

    public const TIPOS = [
        self::FALTA, self::RETARDO, self::SALIDA_ANTICIPADA, self::CHECADA_FALTANTE, self::COMIDA_EXCEDIDA,
        self::COMIDA_NO_REGISTRADA, self::TRABAJO_EN_DESCANSO, self::TRABAJO_EN_FESTIVO,
    ];

    public const ABIERTA = 'abierta';

    public const JUSTIFICADA = 'justificada';

    public const RESUELTA = 'resuelta';

    public const DESCARTADA = 'descartada';

    public const MOTOR = 'motor';

    protected $table = 'incidencias';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'jornada_id', 'fecha', 'tipo', 'origen', 'minuto', 'estatus', 'descripcion',
        'resuelto_por', 'fecha_resolucion', 'comentario_resolucion',
    ];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'fecha_resolucion' => 'immutable_datetime'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }

    public function resolutor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'resuelto_por');
    }
}
