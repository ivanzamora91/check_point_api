<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Suscripcion extends ModeloBase
{
    use Auditable, HasFactory;

    public const ACTIVA = 'activa';

    public const CANCELADA = 'cancelada';

    protected $table = 'suscripciones';

    protected $fillable = [
        'cuenta_id',
        'plan_id',
        'fecha_inicio',
        'fecha_vencimiento',
        'dias_gracia',
        'estatus',
        'registrado_por',
        'nota',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'date',
            'fecha_vencimiento' => 'date',
            'dias_gracia' => 'integer',
        ];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'registrado_por');
    }

    public function avisos(): HasMany
    {
        return $this->hasMany(AvisoSuscripcion::class);
    }

    /** Último día en que la cuenta sigue operando (vencimiento + días de gracia). */
    public function fechaLimiteGracia(): CarbonInterface
    {
        return $this->fecha_vencimiento->copy()->addDays($this->dias_gracia);
    }

    /** programada | en_curso | concluida | cancelada respecto a la fecha dada. */
    public function periodo(CarbonInterface $hoy): string
    {
        return match (true) {
            $this->estatus === self::CANCELADA => 'cancelada',
            $hoy->toDateString() < $this->fecha_inicio->toDateString() => 'programada',
            $hoy->toDateString() > $this->fecha_vencimiento->toDateString() => 'concluida',
            default => 'en_curso',
        };
    }
}
