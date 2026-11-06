<?php

namespace App\Models;

use App\Models\Concerns\CatalogoDeEmpresa;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Puesto extends ModeloBase
{
    use CatalogoDeEmpresa, HasFactory;

    protected $table = 'puestos';

    /** clave_externa = PUESTO_NO_ID de Microsip (importación). */
    protected $fillable = ['clave_externa'];

    public static function columnaAsignacion(): string
    {
        return 'puesto_id';
    }
}
