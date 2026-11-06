<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Corrección manual del saldo de un aniversario, con motivo (RH). */
class AjusteVacaciones extends ModeloBase
{
    use Auditable;

    protected $table = 'ajustes_vacaciones';

    protected $fillable = ['empresa_id', 'empleado_id', 'periodo_vacaciones_id', 'dia', 'motivo', 'usuario_id'];

    protected function casts(): array
    {
        return ['dia' => 'float'];
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoVacaciones::class, 'periodo_vacaciones_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
