<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Puesto de checada compartido que identifica al empleado por su rostro. */
class Kiosco extends ModeloBase
{
    use Auditable;

    protected $table = 'kioscos';

    protected $fillable = [
        'empresa_id', 'nombre', 'ubicacion_laboral_id', 'token_hash', 'codigo_vinculacion_hash', 'fecha_expiracion_codigo',
        'fecha_vinculacion', 'fecha_ultimo_uso', 'activo', 'registrado_por',
    ];

    protected $hidden = ['token_hash', 'codigo_vinculacion_hash'];

    protected $attributes = ['activo' => true];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'fecha_expiracion_codigo' => 'immutable_datetime',
            'fecha_vinculacion' => 'immutable_datetime',
            'fecha_ultimo_uso' => 'immutable_datetime',
        ];
    }

    public function camposNoAuditables(): array
    {
        return ['token_hash', 'codigo_vinculacion_hash', 'fecha_ultimo_uso'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(UbicacionLaboral::class, 'ubicacion_laboral_id')->withTrashed();
    }

    public function verificaciones(): HasMany
    {
        return $this->hasMany(VerificacionFacial::class);
    }
}
