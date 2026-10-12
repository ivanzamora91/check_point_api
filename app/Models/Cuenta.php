<?php

namespace App\Models;

use App\Enums\EstatusCuenta;
use App\Enums\TipoUsuario;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Cuenta extends ModeloBase
{
    use Auditable, EliminacionLogica, HasFactory;

    protected $table = 'cuentas';

    protected $fillable = [
        'nombre',
        'razon_social',
        'rfc',
        'correo_contacto',
        'telefono',
        'estatus',
        'fecha_suspension',
        'motivo_suspension',
        'es_suspension_manual',
    ];

    protected function casts(): array
    {
        return [
            'estatus' => EstatusCuenta::class,
            'fecha_suspension' => 'datetime',
            'es_suspension_manual' => 'boolean',
        ];
    }

    public function suscripciones(): HasMany
    {
        return $this->hasMany(Suscripcion::class);
    }

    /** Suscripción activa con el vencimiento más lejano: define hasta cuándo opera la cuenta. */
    public function ultimaSuscripcion(): HasOne
    {
        return $this->hasOne(Suscripcion::class)
            ->ofMany(['fecha_vencimiento' => 'max', 'id' => 'max'], fn ($q) => $q->where('estatus', Suscripcion::ACTIVA));
    }

    public function administradores(): HasMany
    {
        return $this->hasMany(Usuario::class)->where('tipo', TipoUsuario::Cuenta);
    }

    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class);
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(Usuario::class);
    }

    public function permiteOperar(): bool
    {
        return $this->estatus->permiteOperar();
    }
}
