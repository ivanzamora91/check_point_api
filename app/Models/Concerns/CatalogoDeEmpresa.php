<?php

namespace App\Models\Concerns;

use App\Models\AsignacionLaboral;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catálogos organizacionales que pertenecen a una empresa (divisiones, departamentos, puestos).
 */
trait CatalogoDeEmpresa
{
    use Auditable, EliminacionLogica;

    /** Columna de asignaciones_laborales que apunta a este catálogo. */
    abstract public static function columnaAsignacion(): string;

    public function initializeCatalogoDeEmpresa(): void
    {
        $this->mergeFillable(['empresa_id', 'clave', 'nombre', 'activo']);
        $this->mergeCasts(['activo' => 'boolean']);

        // Igual que el default de la columna, para que un registro recién creado no responda activo: null.
        $this->attributes['activo'] ??= true;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** Todas las asignaciones (actuales e históricas) que usan este catálogo. */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionLaboral::class, static::columnaAsignacion());
    }

    /** Asignaciones actuales: un registro por empleado que hoy lo tiene asignado. */
    public function asignacionesVigentes(): HasMany
    {
        return $this->asignaciones()->whereNull('fecha_fin');
    }

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }
}
