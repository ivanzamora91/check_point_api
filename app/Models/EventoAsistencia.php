<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una checada (entrada, salida o comida) con la evidencia con que se validó. */
class EventoAsistencia extends ModeloBase
{
    use Auditable;

    public const ENTRADA = 'entrada';

    public const SALIDA = 'salida';

    public const SALIDA_COMIDA = 'salida_comida';

    public const REGRESO_COMIDA = 'regreso_comida';

    public const TIPOS = [self::ENTRADA, self::SALIDA, self::SALIDA_COMIDA, self::REGRESO_COMIDA];

    public const ACEPTADO = 'aceptado';

    public const PENDIENTE = 'pendiente_revision';

    public const RECHAZADO = 'rechazado';

    public const ANULADO = 'anulado';

    /** Estatus que cuentan para la secuencia y el cálculo. */
    public const VALIDOS = [self::ACEPTADO, self::PENDIENTE];

    public const ORIGEN_MOVIL = 'movil';

    /** El propio empleado desde el portal web. */
    public const ORIGEN_WEB = 'web';

    public const ORIGEN_MANUAL = 'manual';

    public const ORIGEN_KIOSCO = 'kiosco';

    protected $table = 'eventos_asistencia';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'tipo', 'metodo', 'origen',
        'fecha_hora_evento', 'fecha_hora_dispositivo', 'fecha_hora_recepcion', 'es_fuera_linea',
        'latitud', 'longitud', 'precision_metro', 'ubicacion_laboral_id', 'distancia_metro', 'es_dentro_geocerca',
        'identificador_dispositivo', 'verificacion_facial_id', 'kiosco_id', 'politica_aplicada', 'estatus', 'codigo_motivo', 'motivo',
        'clave_idempotencia', 'evento_origen_id', 'creado_por', 'revisado_por', 'fecha_revision', 'comentario_revision',
    ];

    protected function casts(): array
    {
        return [
            'fecha_hora_evento' => 'immutable_datetime',
            'fecha_hora_dispositivo' => 'immutable_datetime',
            'fecha_hora_recepcion' => 'immutable_datetime',
            'fecha_revision' => 'immutable_datetime',
            'es_fuera_linea' => 'boolean',
            'es_dentro_geocerca' => 'boolean',
            'latitud' => 'float',
            'longitud' => 'float',
            'precision_metro' => 'integer',
            'distancia_metro' => 'integer',
            'politica_aplicada' => 'array',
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

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(UbicacionLaboral::class, 'ubicacion_laboral_id')->withTrashed();
    }

    public function kiosco(): BelongsTo
    {
        return $this->belongsTo(Kiosco::class);
    }

    public function verificacionFacial(): BelongsTo
    {
        return $this->belongsTo(VerificacionFacial::class);
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'revisado_por');
    }

    public function eventoOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'evento_origen_id');
    }

    public function scopeValidos(Builder $query): Builder
    {
        return $query->whereIn('estatus', self::VALIDOS);
    }
}
