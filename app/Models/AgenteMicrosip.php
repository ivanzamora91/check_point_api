<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Agente de Microsip instalado en la PC de RH (plan, sección 13.1). */
class AgenteMicrosip extends ModeloBase
{
    use Auditable;

    /** Sin latido en este tiempo se considera fuera de línea (el agente reporta cada 15 minutos). */
    public const MINUTOS_EN_LINEA = 30;

    protected $table = 'agentes_microsip';

    protected $fillable = [
        'empresa_id', 'nombre', 'nombre_equipo', 'version', 'token_hash', 'codigo_vinculacion_hash', 'fecha_expiracion_codigo',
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
        return ['token_hash', 'codigo_vinculacion_hash', 'fecha_ultimo_uso', 'version', 'nombre_equipo'];
    }

    public function enLinea(): bool
    {
        return $this->token_hash !== null
            && $this->fecha_ultimo_uso?->greaterThan(CarbonImmutable::now()->subMinutes(self::MINUTOS_EN_LINEA)) === true;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ordenes(): HasMany
    {
        return $this->hasMany(OrdenMicrosip::class);
    }
}
