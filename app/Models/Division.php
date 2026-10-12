<?php

namespace App\Models;

use App\Models\Concerns\CatalogoDeEmpresa;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Division extends ModeloBase
{
    use CatalogoDeEmpresa, HasFactory;

    protected $table = 'divisiones';

    public static function columnaAsignacion(): string
    {
        return 'division_id';
    }

    public function departamentos(): HasMany
    {
        return $this->hasMany(Departamento::class);
    }
}
