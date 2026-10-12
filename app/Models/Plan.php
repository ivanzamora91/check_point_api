<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Plan extends ModeloBase
{
    use Auditable, HasFactory;

    protected $table = 'planes';

    protected $attributes = [
        'activo' => true,
        'incluye_facial' => false,
        'incluye_kiosco' => false,
    ];

    protected $fillable = [
        'nombre',
        'descripcion',
        'limite_empresa',
        'limite_empleado',
        'incluye_facial',
        'incluye_kiosco',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'incluye_facial' => 'boolean',
            'incluye_kiosco' => 'boolean',
            'activo' => 'boolean',
        ];
    }
}
