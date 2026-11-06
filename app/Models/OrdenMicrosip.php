<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Orden para el agente de Microsip: exportar incidencias a una nómina o revertir lo exportado.
 * Es también la bitácora de la integración: quién la pidió, qué agente la tomó y con qué resultado.
 */
class OrdenMicrosip extends ModeloBase
{
    public const TIPOS = ['exportar', 'revertir', 'importar', 'vacaciones', 'saldos_vacaciones'];

    /** Las que escriben en una nómina de Microsip (permiso microsip.exportar); importar va aparte (empleados.importar). */
    public const TIPOS_NOMINA = ['exportar', 'revertir'];

    /** El código sólo sirve unos minutos: el portal se lo pasa al agente de inmediato. */
    public const MINUTOS_VIGENCIA = 10;

    protected $table = 'ordenes_microsip';

    protected $fillable = [
        'empresa_id', 'agente_microsip_id', 'tipo', 'nomina_microsip', 'contenido', 'codigo_hash', 'fecha_expiracion',
        'estatus', 'resultado', 'mensaje', 'fecha_toma', 'fecha_conclusion', 'fecha_aplicacion', 'solicitado_por', 'aplicado_por',
    ];

    protected $hidden = ['codigo_hash'];

    protected $attributes = ['estatus' => 'pendiente'];

    protected function casts(): array
    {
        return [
            'nomina_microsip' => 'integer',
            'contenido' => 'array',
            'resultado' => 'array',
            'fecha_expiracion' => 'immutable_datetime',
            'fecha_toma' => 'immutable_datetime',
            'fecha_conclusion' => 'immutable_datetime',
            'fecha_aplicacion' => 'immutable_datetime',
        ];
    }

    /**
     * Crea la orden con su código de un solo uso; sólo se guarda el hash. El portal pasa el código al agente.
     *
     * @return array{0: self, 1: string}
     */
    public static function emitir(Empresa $empresa, string $tipo, ?int $nomina, ?array $contenido, Usuario $solicitante): array
    {
        $codigo = Str::random(48);
        $orden = $empresa->ordenesMicrosip()->create([
            'tipo' => $tipo,
            'nomina_microsip' => $nomina,
            'contenido' => $contenido,
            'codigo_hash' => hash('sha256', $codigo),
            'fecha_expiracion' => CarbonImmutable::now('UTC')->addMinutes(self::MINUTOS_VIGENCIA),
            'solicitado_por' => $solicitante->id,
        ]);

        return [$orden, $codigo];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function agente(): BelongsTo
    {
        return $this->belongsTo(AgenteMicrosip::class, 'agente_microsip_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'solicitado_por');
    }
}
