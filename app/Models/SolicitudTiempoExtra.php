<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud de pago de tiempo extra de un día, con su revisión. */
class SolicitudTiempoExtra extends ModeloBase
{
    use Auditable;

    public const PENDIENTE = 'pendiente';

    public const APROBADA = 'aprobada';

    public const PARCIAL = 'parcial';

    public const RECHAZADA = 'rechazada';

    public const CANCELADA = 'cancelada';

    /** Ocupan el día: no se puede pedir otra mientras exista una de éstas. */
    public const ACTIVAS = [self::PENDIENTE, self::APROBADA, self::PARCIAL];

    /** Motivo con que queda registrada la autorización directa (sin que nadie lo pidiera). */
    public const MOTIVO_DIRECTA = 'Autorización del extra calculado';

    /** Con minutos autorizados. */
    public const AUTORIZADAS = [self::APROBADA, self::PARCIAL];

    protected $table = 'solicitudes_tiempo_extra';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'fecha', 'jornada_id', 'minuto_calculado', 'minuto_solicitado', 'minuto_aprobado',
        'motivo', 'estatus', 'solicitado_por', 'revisado_por', 'fecha_revision', 'comentario',
    ];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'fecha_revision' => 'immutable_datetime'];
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

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'solicitado_por');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'revisado_por');
    }

    /** La decidió el autorizador sin justificación previa del empleado o su supervisor. */
    public function esDirecta(): bool
    {
        return $this->motivo === self::MOTIVO_DIRECTA && $this->solicitado_por === $this->revisado_por;
    }
}
