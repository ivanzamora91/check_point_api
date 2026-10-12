<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cambio puntual a lo programado, para toda la empresa (sin empleado) o para un empleado. */
class ExcepcionCalendario extends ModeloBase
{
    use Auditable;

    public const DESCANSO = 'descanso';

    public const LABORAL = 'laboral';

    public const CAMBIO_TURNO = 'cambio_turno';

    protected $table = 'excepciones_calendario';

    protected $fillable = ['empresa_id', 'empleado_id', 'fecha', 'tipo', 'turno_id', 'motivo', 'registrado_por'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class)->withTrashed();
    }
}
