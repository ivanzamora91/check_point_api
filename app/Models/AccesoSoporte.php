<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una consulta hecha en modo soporte (qué ruta, en qué empresa y con qué resultado). */
class AccesoSoporte extends ModeloBase
{
    const UPDATED_AT = null;

    protected $table = 'accesos_soporte';

    protected $fillable = ['sesion_soporte_id', 'empresa_id', 'metodo', 'ruta', 'codigo_respuesta'];

    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionSoporte::class, 'sesion_soporte_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
