<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un paso de la aprobación de una solicitud de vacaciones (jefe directo, Recursos Humanos). */
class AprobacionPermiso extends ModeloBase
{
    use Auditable;

    public const PENDIENTE = 'pendiente';

    public const APROBADO = 'aprobado';

    public const RECHAZADO = 'rechazado';

    public const OMITIDO = 'omitido';

    protected $table = 'aprobaciones_permisos';

    protected $fillable = [
        'permiso_laboral_id', 'paso', 'tipo', 'aprobador_id', 'estatus', 'resuelto_por', 'fecha_resolucion', 'comentario',
    ];

    protected $attributes = ['estatus' => self::PENDIENTE];

    protected function casts(): array
    {
        return ['paso' => 'integer', 'fecha_resolucion' => 'immutable_datetime'];
    }

    public function permiso(): BelongsTo
    {
        return $this->belongsTo(PermisoLaboral::class, 'permiso_laboral_id');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'aprobador_id');
    }

    public function resolutor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'resuelto_por');
    }
}
