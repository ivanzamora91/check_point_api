<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un intento de verificación facial (exitoso o no). Sin imágenes: sólo puntajes. */
class VerificacionFacial extends ModeloBase
{
    public const COINCIDE = 'coincide';

    public const NO_COINCIDE = 'no_coincide';

    public const AMBIGUO = 'ambiguo';

    public const SIN_ROSTRO = 'sin_rostro';

    public const PRUEBA_VIDA_FALLIDA = 'prueba_vida_fallida';

    public const SIN_PERFIL = 'sin_perfil';

    protected $table = 'verificaciones_faciales';

    protected $fillable = [
        'empresa_id', 'empleado_id', 'perfil_facial_id', 'kiosco_id', 'contexto', 'resultado',
        'puntaje_coincidencia', 'puntaje_segundo', 'giro_cabeza', 'captura', 'milisegundo',
    ];

    protected function casts(): array
    {
        return [
            'puntaje_coincidencia' => 'float',
            'puntaje_segundo' => 'float',
            'giro_cabeza' => 'float',
        ];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function kiosco(): BelongsTo
    {
        return $this->belongsTo(Kiosco::class);
    }
}
