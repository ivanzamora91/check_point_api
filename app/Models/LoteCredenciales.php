<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoteCredenciales extends ModeloBase
{
    public const PENDIENTE = 'pendiente';

    public const PROCESANDO = 'procesando';

    public const COMPLETADO = 'completado';

    public const FALLIDO = 'fallido';

    protected $table = 'lotes_credenciales';

    protected $fillable = [
        'empresa_id',
        'generado_por',
        'filtro',
        'requiere_cambio_contrasena',
        'estatus',
        'total',
        'archivo_ruta',
        'fecha_expiracion',
        'mensaje_error',
    ];

    protected $attributes = [
        'estatus' => self::PENDIENTE,
        'total' => 0,
    ];

    protected function casts(): array
    {
        return [
            'filtro' => 'array',
            'requiere_cambio_contrasena' => 'boolean',
            'fecha_expiracion' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function generador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'generado_por');
    }

    /** ¿Todavía se pueden descargar las contraseñas? */
    public function disponible(): bool
    {
        return $this->estatus === self::COMPLETADO
            && $this->archivo_ruta !== null
            && $this->fecha_expiracion?->isFuture();
    }
}
