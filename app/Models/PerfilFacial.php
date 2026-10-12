<?php

namespace App\Models;

use App\Casts\PlantillasCifradas;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Rostro registrado de un empleado: plantillas cifradas y constancia del consentimiento. */
class PerfilFacial extends ModeloBase
{
    use Auditable;

    public const ACTIVO = 'activo';

    public const REVOCADO = 'revocado';

    protected $table = 'perfiles_faciales';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'plantilla', 'muestra', 'calidad', 'version_modelo', 'estatus',
        'version_aviso', 'fecha_consentimiento', 'registrado_por', 'revocado_por', 'fecha_revocacion', 'motivo_revocacion',
    ];

    protected $hidden = ['plantilla'];

    protected function casts(): array
    {
        return [
            'plantilla' => PlantillasCifradas::class,
            'calidad' => 'float',
            'fecha_consentimiento' => 'immutable_datetime',
            'fecha_revocacion' => 'immutable_datetime',
        ];
    }

    /** La plantilla nunca va a la bitácora de auditoría. */
    public function camposNoAuditables(): array
    {
        return ['plantilla'];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'registrado_por');
    }

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('estatus', self::ACTIVO);
    }
}
