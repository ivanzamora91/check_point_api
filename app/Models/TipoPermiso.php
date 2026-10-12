<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Clase de permiso laboral de la empresa (vacaciones, incapacidad, con o sin goce…). */
class TipoPermiso extends ModeloBase
{
    use Auditable;

    /** Se crean la primera vez que la empresa consulta su catálogo. */
    public const INICIALES = [
        ['clave' => 'VAC', 'nombre' => 'Vacaciones', 'es_con_goce' => true],
        ['clave' => 'INC', 'nombre' => 'Incapacidad', 'es_con_goce' => false],
        ['clave' => 'PCG', 'nombre' => 'Permiso con goce de sueldo', 'es_con_goce' => true],
        ['clave' => 'PSG', 'nombre' => 'Permiso sin goce de sueldo', 'es_con_goce' => false],
    ];

    protected $table = 'tipos_permisos';

    protected $fillable = ['empresa_id', 'clave', 'nombre', 'es_con_goce', 'activo'];

    protected $attributes = ['activo' => true, 'es_con_goce' => true];

    protected function casts(): array
    {
        return ['es_con_goce' => 'boolean', 'activo' => 'boolean'];
    }

    public function permisos(): HasMany
    {
        return $this->hasMany(PermisoLaboral::class);
    }
}
