<?php

namespace App\Models;

use App\Models\Concerns\Auditable;

class DiaFestivo extends ModeloBase
{
    use Auditable;

    protected $table = 'dias_festivos';

    protected $fillable = ['empresa_id', 'fecha', 'nombre', 'es_obligatorio'];

    protected $attributes = ['es_obligatorio' => true];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'es_obligatorio' => 'boolean'];
    }
}
