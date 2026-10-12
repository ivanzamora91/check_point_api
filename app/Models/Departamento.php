<?php

namespace App\Models;

use App\Models\Concerns\CatalogoDeEmpresa;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Departamento extends ModeloBase
{
    use CatalogoDeEmpresa, HasFactory;

    protected $table = 'departamentos';

    public static function columnaAsignacion(): string
    {
        return 'departamento_id';
    }

    protected $fillable = ['division_id'];

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }
}
