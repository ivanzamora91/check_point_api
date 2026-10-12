<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoliticaAsistencia extends ModeloBase
{
    public const EMPRESA = 'empresa';

    public const DEPARTAMENTO = 'departamento';

    public const PUESTO = 'puesto';

    public const EMPLEADO = 'empleado';

    /** Del más específico al más general: el primero que define un campo gana. */
    public const PRIORIDAD = [self::EMPLEADO, self::PUESTO, self::DEPARTAMENTO, self::EMPRESA];

    protected $table = 'politicas_asistencia';

    protected $fillable = ['empresa_id', 'nivel', 'referencia_id', 'activo'];

    protected $attributes = ['activo' => true];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionPolitica::class);
    }

    /** Versión que rige en la fecha (Y-m-d). */
    public function versionVigente(string $fecha): ?VersionPolitica
    {
        return $this->versiones()
            ->whereDate('fecha_inicio_vigencia', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('fecha_fin_vigencia')->orWhereDate('fecha_fin_vigencia', '>=', $fecha))
            ->latest('fecha_inicio_vigencia')
            ->first();
    }
}
