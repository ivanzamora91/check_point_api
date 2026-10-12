<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rotacion extends ModeloBase
{
    use Auditable, EliminacionLogica;

    public const POR_DIA = 'dia';

    public const POR_SEMANA = 'semana';

    protected $table = 'rotaciones';

    protected $fillable = ['empresa_id', 'nombre', 'unidad', 'activo'];

    protected $attributes = ['activo' => true, 'unidad' => self::POR_SEMANA];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function pasos(): HasMany
    {
        return $this->hasMany(PasoRotacion::class)->orderBy('posicion');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionTurno::class);
    }

    public function asignacionesVigentes(): HasMany
    {
        return $this->asignaciones()->whereNull('fecha_fin');
    }
}
