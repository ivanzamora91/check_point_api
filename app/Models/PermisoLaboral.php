<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ausencia justificada por días (vacaciones, incapacidad, permiso). Sólo la autorizada evita la falta. */
class PermisoLaboral extends ModeloBase
{
    use Auditable;

    public const PENDIENTE = 'pendiente';

    public const AUTORIZADO = 'autorizado';

    public const RECHAZADO = 'rechazado';

    public const CANCELADO = 'cancelado';

    protected $table = 'permisos_laborales';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'tipo_permiso_id', 'fecha_inicio', 'fecha_fin', 'estatus', 'motivo',
        'solicitado_por', 'autorizado_por', 'fecha_autorizacion', 'comentario',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'date',
            'fecha_fin' => 'date',
            'fecha_autorizacion' => 'immutable_datetime',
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

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoPermiso::class, 'tipo_permiso_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'solicitado_por');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'autorizado_por');
    }

    /** Permisos que se traslapan con el rango de fechas. */
    public function scopeEnRango(Builder $query, string $desde, string $hasta): Builder
    {
        return $query->whereDate('fecha_inicio', '<=', $hasta)->whereDate('fecha_fin', '>=', $desde);
    }

    public function dias(): int
    {
        return (int) $this->fecha_inicio->diffInDays($this->fecha_fin) + 1;
    }
}
