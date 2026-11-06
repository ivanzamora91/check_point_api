<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cómo maneja la empresa las vacaciones en Kron (plan, sección 14). Sin renglón o con activo = false,
 * las vacaciones son un tipo de permiso más, sin saldo ni aprobación por pasos.
 */
class PoliticaVacaciones extends ModeloBase
{
    use Auditable;

    public const JEFE_DIRECTO = 'jefe_directo';

    public const RECURSOS_HUMANOS = 'recursos_humanos';

    public const PASOS = [self::JEFE_DIRECTO, self::RECURSOS_HUMANOS];

    public const ENVIOS_MICROSIP = ['ninguno', 'prenomina', 'documento'];

    /** Días por años de antigüedad según la LFT (reforma de 2023). */
    public const TABLA_LFT = [
        ['desde' => 1, 'hasta' => 1, 'dias' => 12],
        ['desde' => 2, 'hasta' => 2, 'dias' => 14],
        ['desde' => 3, 'hasta' => 3, 'dias' => 16],
        ['desde' => 4, 'hasta' => 4, 'dias' => 18],
        ['desde' => 5, 'hasta' => 5, 'dias' => 20],
        ['desde' => 6, 'hasta' => 10, 'dias' => 22],
        ['desde' => 11, 'hasta' => 15, 'dias' => 24],
        ['desde' => 16, 'hasta' => 20, 'dias' => 26],
        ['desde' => 21, 'hasta' => 25, 'dias' => 28],
        ['desde' => 26, 'hasta' => 30, 'dias' => 30],
        ['desde' => 31, 'hasta' => 35, 'dias' => 32],
    ];

    protected $table = 'politicas_vacaciones';

    protected $fillable = [
        'empresa_id', 'activo', 'tabla_dia', 'mes_caducidad', 'dia_anticipacion', 'dia_maximo_solicitud', 'paso',
        'envio_microsip', 'fecha_corte',
    ];

    protected $attributes = ['activo' => false, 'dia_anticipacion' => 0, 'envio_microsip' => 'prenomina'];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'tabla_dia' => 'array',
            'paso' => 'array',
            'mes_caducidad' => 'integer',
            'dia_anticipacion' => 'integer',
            'dia_maximo_solicitud' => 'integer',
            'fecha_corte' => 'immutable_date',
        ];
    }

    /** Política por omisión (apagada) para una empresa que nunca la configuró. */
    public static function porOmision(Empresa $empresa): self
    {
        return new self([
            'empresa_id' => $empresa->id,
            'activo' => false,
            'tabla_dia' => self::TABLA_LFT,
            'paso' => self::PASOS,
            'envio_microsip' => 'prenomina',
        ]);
    }

    /** Días que corresponden al cumplir ese año de antigüedad; pasado el último rango, los del último. */
    public function diasPorAntiguedad(int $anio): int
    {
        $tabla = collect($this->tabla_dia)->sortBy('desde')->values();
        $rango = $tabla->first(fn ($r) => $anio >= $r['desde'] && $anio <= $r['hasta']);

        return (int) ($rango['dias'] ?? $tabla->last()['dias'] ?? 0);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
