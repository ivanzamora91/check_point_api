<?php

namespace App\Models;

use App\Models\Concerns\CatalogoDeEmpresa;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Departamento extends ModeloBase
{
    use CatalogoDeEmpresa, HasFactory;

    protected $table = 'departamentos';

    public static function columnaAsignacion(): string
    {
        return 'departamento_id';
    }

    /** clave_externa = DEPTO_NO_ID de Microsip (importación). */
    protected $fillable = ['division_id', 'clave_externa', 'jefe_empleado_id'];

    /** Jefe de todos sus empleados, salvo los que tengan uno propio en su asignación. */
    public function jefe(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'jefe_empleado_id');
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }
}
