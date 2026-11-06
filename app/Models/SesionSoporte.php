<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ventana de soporte de un administrador del sistema sobre una cuenta: sólo lectura, con motivo y vencimiento.
 * Sin Auditable a propósito: se audita aquí (y en accesos_soporte), no en la bitácora del cliente.
 */
class SesionSoporte extends ModeloBase
{
    /** Duraciones permitidas, en minutos. */
    public const DURACIONES = [30, 60, 120, 240];

    protected $table = 'sesiones_soporte';

    protected $fillable = ['usuario_id', 'token_id', 'cuenta_id', 'motivo', 'fecha_inicio', 'fecha_vencimiento', 'fecha_cierre', 'ip'];

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'immutable_datetime',
            'fecha_vencimiento' => 'immutable_datetime',
            'fecha_cierre' => 'immutable_datetime',
        ];
    }

    /** @param  Builder<self>  $consulta */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('fecha_cierre')->where('fecha_vencimiento', '>', CarbonImmutable::now());
    }

    /**
     * Sesiones abiertas desde este inicio de sesión (token) del administrador.
     *
     * @param  Builder<self>  $consulta
     */
    public function scopeDelAcceso(Builder $consulta, Usuario $usuario): void
    {
        $token = $usuario->idTokenActual();

        $consulta->where('usuario_id', $usuario->getKey())
            ->when($token, fn ($q) => $q->where('token_id', $token), fn ($q) => $q->whereNull('token_id'));
    }

    public function estaVigente(): bool
    {
        return $this->fecha_cierre === null && $this->fecha_vencimiento->isFuture();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function accesos(): HasMany
    {
        return $this->hasMany(AccesoSoporte::class);
    }
}
