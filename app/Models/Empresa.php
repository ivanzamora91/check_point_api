<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends ModeloBase
{
    use Auditable, EliminacionLogica, HasFactory;

    protected $table = 'empresas';

    /** Mismos defaults que las columnas, para respuestas correctas justo después de crear. */
    protected $attributes = [
        'activo' => true,
        'zona_horaria' => 'America/Mexico_City',
    ];

    protected $fillable = [
        'cuenta_id',
        'clave',
        'nombre',
        'razon_social',
        'rfc',
        'zona_horaria',
        'logo_ruta',
        'configuracion',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'configuracion' => 'array',
            'activo' => 'boolean',
        ];
    }

    /**
     * Rutas anidadas (/empresas/{empresa}/divisiones/{division}): Laravel pluraliza en inglés
     * ("divisions"); aquí se indica la relación en español.
     */
    protected function childRouteBindingRelationshipName($childType): string
    {
        return [
            'division' => 'divisiones',
            'lote' => 'lotesCredenciales',
            'ubicacion' => 'ubicaciones',
            'rotacion' => 'rotaciones',
            'excepcion' => 'excepciones',
            'evento' => 'eventosAsistencia',
            'tipo' => 'tiposPermisos',
            'permiso' => 'permisosLaborales',
            'calculo' => 'ejecucionesCalculo',
            'solicitud' => 'solicitudesTiempoExtra',
            'agente' => 'agentesMicrosip',
            'orden' => 'ordenesMicrosip',
        ][$childType] ?? parent::childRouteBindingRelationshipName($childType);
    }

    public function agentesMicrosip(): HasMany
    {
        return $this->hasMany(AgenteMicrosip::class);
    }

    public function ordenesMicrosip(): HasMany
    {
        return $this->hasMany(OrdenMicrosip::class);
    }

    public function jornadas(): HasMany
    {
        return $this->hasMany(Jornada::class);
    }

    public function incidencias(): HasMany
    {
        return $this->hasMany(Incidencia::class);
    }

    public function tiposPermisos(): HasMany
    {
        return $this->hasMany(TipoPermiso::class);
    }

    public function permisosLaborales(): HasMany
    {
        return $this->hasMany(PermisoLaboral::class);
    }

    public function ejecucionesCalculo(): HasMany
    {
        return $this->hasMany(EjecucionCalculo::class);
    }

    public function solicitudesTiempoExtra(): HasMany
    {
        return $this->hasMany(SolicitudTiempoExtra::class);
    }

    public function kioscos(): HasMany
    {
        return $this->hasMany(Kiosco::class);
    }

    public function perfilesFaciales(): HasMany
    {
        return $this->hasMany(PerfilFacial::class);
    }

    public function eventosAsistencia(): HasMany
    {
        return $this->hasMany(EventoAsistencia::class);
    }

    public function ubicaciones(): HasMany
    {
        return $this->hasMany(UbicacionLaboral::class);
    }

    public function politicas(): HasMany
    {
        return $this->hasMany(PoliticaAsistencia::class);
    }

    public function turnos(): HasMany
    {
        return $this->hasMany(Turno::class);
    }

    public function rotaciones(): HasMany
    {
        return $this->hasMany(Rotacion::class);
    }

    public function festivos(): HasMany
    {
        return $this->hasMany(DiaFestivo::class);
    }

    public function excepciones(): HasMany
    {
        return $this->hasMany(ExcepcionCalendario::class);
    }

    public function lotesCredenciales(): HasMany
    {
        return $this->hasMany(LoteCredenciales::class);
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function divisiones(): HasMany
    {
        return $this->hasMany(Division::class);
    }

    public function departamentos(): HasMany
    {
        return $this->hasMany(Departamento::class);
    }

    public function puestos(): HasMany
    {
        return $this->hasMany(Puesto::class);
    }

    public function empleados(): HasMany
    {
        return $this->hasMany(Empleado::class);
    }
}
