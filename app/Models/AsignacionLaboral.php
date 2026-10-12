<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsignacionLaboral extends ModeloBase
{
    use Auditable;

    protected $table = 'asignaciones_laborales';

    protected $fillable = [
        'empleado_id',
        'empresa_id',
        'division_id',
        'departamento_id',
        'puesto_id',
        'jefe_empleado_id',
        'fecha_inicio',
        'fecha_fin',
        'motivo',
        'registrado_por',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'date',
            'fecha_fin' => 'date',
        ];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }

    public function puesto(): BelongsTo
    {
        return $this->belongsTo(Puesto::class);
    }

    public function jefe(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'jefe_empleado_id');
    }
}
