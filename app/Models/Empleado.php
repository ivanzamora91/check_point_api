<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Empleado extends ModeloBase
{
    use Auditable, EliminacionLogica, HasFactory;

    public const ALTA = 'alta';

    public const BAJA = 'baja';

    protected $table = 'empleados';

    protected $fillable = [
        'empresa_id',
        'clave_externa', // EMPLEADO_ID de Microsip (importación)
        'numero_empleado',
        'nombre',
        'apellido_paterno',
        'apellido_materno',
        'curp',
        'rfc',
        'nss',
        'correo',
        'telefono',
        'foto_ruta',
        'estatus',
        'fecha_alta',
        'fecha_baja',
        'motivo_baja',
        'usuario_id',
    ];

    protected function casts(): array
    {
        return [
            'fecha_alta' => 'date',
            'fecha_baja' => 'date',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionLaboral::class);
    }

    /** Asignación sin fecha de fin: departamento, puesto y jefe actuales. */
    public function asignacionVigente(): HasOne
    {
        return $this->hasOne(AsignacionLaboral::class)->whereNull('fecha_fin')->latestOfMany('fecha_inicio');
    }

    public function asignacionesTurno(): HasMany
    {
        return $this->hasMany(AsignacionTurno::class);
    }

    public function asignacionTurnoVigente(): HasOne
    {
        return $this->hasOne(AsignacionTurno::class)->whereNull('fecha_fin')->latestOfMany('fecha_inicio');
    }

    /** Asignación laboral (departamento, puesto) que regía en la fecha Y-m-d. */
    public function asignacionEn(string $fecha): ?AsignacionLaboral
    {
        return $this->asignaciones()
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $fecha))
            ->latest('fecha_inicio')
            ->first();
    }

    public function jornadas(): HasMany
    {
        return $this->hasMany(Jornada::class);
    }

    public function periodosVacaciones(): HasMany
    {
        return $this->hasMany(PeriodoVacaciones::class)->orderBy('aniversario');
    }

    public function permisosLaborales(): HasMany
    {
        return $this->hasMany(PermisoLaboral::class);
    }

    public function solicitudesTiempoExtra(): HasMany
    {
        return $this->hasMany(SolicitudTiempoExtra::class);
    }

    public function perfilFacial(): HasOne
    {
        return $this->hasOne(PerfilFacial::class)->where('estatus', PerfilFacial::ACTIVO)->latestOfMany();
    }

    public function eventosAsistencia(): HasMany
    {
        return $this->hasMany(EventoAsistencia::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoEstatus::class);
    }

    public function scopeEnAlta(Builder $query): Builder
    {
        return $query->where('estatus', self::ALTA);
    }

    public function estaEnAlta(): bool
    {
        return $this->estatus === self::ALTA;
    }

    public function nombreCompleto(): string
    {
        return trim("{$this->nombre} {$this->apellido_paterno} {$this->apellido_materno}");
    }

    /**
     * Jefe directo: el de su asignación vigente (excepción por empleado) o, si no tiene, el de su departamento.
     * El jefe de un departamento no es su propio jefe: para él sólo cuenta el de su asignación.
     */
    public function jefeDirecto(): ?Empleado
    {
        $asignacion = $this->asignacionVigente;
        if ($asignacion?->jefe_empleado_id) {
            return $asignacion->jefe;
        }

        $jefe = $asignacion?->departamento?->jefe;

        return $jefe && $jefe->id !== $this->id ? $jefe : null;
    }

    /** De dónde sale su jefe directo: asignacion | departamento | null. */
    public function origenJefe(): ?string
    {
        if ($this->asignacionVigente?->jefe_empleado_id) {
            return 'asignacion';
        }

        return $this->jefeDirecto() ? 'departamento' : null;
    }
}
