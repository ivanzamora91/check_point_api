<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Auditoria extends ModeloBase
{
    const UPDATED_AT = null;

    protected $table = 'auditorias';

    protected $fillable = [
        'usuario_id',
        'cuenta_id',
        'empresa_id',
        'accion',
        'entidad',
        'entidad_id',
        'valor_anterior',
        'valor_nuevo',
        'motivo',
        'ip',
        'agente_usuario',
    ];

    protected function casts(): array
    {
        return [
            'valor_anterior' => 'array',
            'valor_nuevo' => 'array',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
