<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MovimientoEstatus extends ModeloBase
{
    const UPDATED_AT = null;

    public const ALTA = 'alta';

    public const BAJA = 'baja';

    public const REINGRESO = 'reingreso';

    protected $table = 'movimientos_estatus';

    protected $fillable = ['empleado_id', 'tipo', 'fecha', 'motivo', 'usuario_id'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
