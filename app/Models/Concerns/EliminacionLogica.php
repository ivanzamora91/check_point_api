<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SoftDeletes con la columna `fecha_eliminacion`.
 */
trait EliminacionLogica
{
    use SoftDeletes;

    public function getDeletedAtColumn(): string
    {
        return 'fecha_eliminacion';
    }
}
