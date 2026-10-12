<?php

namespace App\Models;

use App\Models\Concerns\CatalogoDeEmpresa;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Puesto extends ModeloBase
{
    use CatalogoDeEmpresa, HasFactory;

    protected $table = 'puestos';

    public static function columnaAsignacion(): string
    {
        return 'puesto_id';
    }
}
