<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Modelo base del dominio: marcas de tiempo en español.
 * Cada modelo hijo debe declarar su $table (Laravel infiere nombres en inglés).
 */
abstract class ModeloBase extends Model
{
    const CREATED_AT = 'fecha_creacion';

    const UPDATED_AT = 'fecha_actualizacion';
}
